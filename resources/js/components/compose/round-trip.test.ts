// Register the DOM before anything that builds a ProseMirror view.
import './test-dom.ts';

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { Editor } from '@tiptap/core';
import type { JSONContent } from '@tiptap/core';
import { createComposeEditorOptions, parseMarkdown, serializeMarkdown } from './editor-extensions.ts';

function makeEditor(): Editor {
    return new Editor({
        element: document.createElement('div'),
        ...createComposeEditorOptions({ initialMarkdown: '', onChange: () => {} }),
    });
}

const editor = makeEditor();

function typedDoc(text: string): JSONContent {
    const lines = (paragraph: string): JSONContent[] =>
        paragraph.split('\n').flatMap((line, i) => [...(i > 0 ? [{ type: 'hardBreak' }] : []), ...(line ? [{ type: 'text', text: line }] : [])]);
    return { type: 'doc', content: text.split('\n\n').map((paragraph) => ({ type: 'paragraph', content: lines(paragraph) })) };
}

/**
 * Trailing block separators the serializer appends carry no meaning, so the ends are trimmed; no
 * fixture here depends on edge whitespace.
 */
function roundTrip(md: string): string {
    parseMarkdown(editor, md);
    return serializeMarkdown(editor).trim();
}

function hasRawHtmlTag(md: string): boolean {
    return /<[A-Za-z]/.test(md);
}

function docText(md: string): string {
    parseMarkdown(editor, md);
    return editor.getText().trim();
}

function firstTableRowCells(md: string): string[] {
    parseMarkdown(editor, md);
    const doc: JSONContent = editor.getJSON();
    const table = doc.content?.find((node) => node.type === 'table');
    const row = table?.content?.[0];
    return (row?.content ?? []).map((cell: JSONContent) =>
        ((cell.content?.[0]?.content ?? []) as JSONContent[]).map((t) => t.text ?? '').join(''),
    );
}

function firstListItemParagraphs(md: string): string[] {
    parseMarkdown(editor, md);
    const doc: JSONContent = editor.getJSON();
    const list = doc.content?.find((node) => node.type === 'bulletList' || node.type === 'orderedList');
    const item = list?.content?.[0];
    return (item?.content ?? [])
        .filter((node) => node.type === 'paragraph')
        .map((para) => (para.content ?? []).map((t) => t.text ?? '').join(''));
}

// ─── tier 1: exact preservation ────────────────────────────────────────────────────────────────

for (const md of [
    '**bold**',
    '*italic*',
    '~~strike~~',
    '`code`',
    '# h1',
    '## h2',
    '### h3',
    '#### h4',
    '##### h5',
    '###### h6',
    '```\ncode block\n```',
    '```js\nconst x = 1\n```',
    '[text](https://example.com)',
    '- a\n- b',
    '- a\n  - b\n    - c',
    '1. one\n2. two',
    '3. three\n4. four',
    '> quote',
    '---',
    // A task-like line inside a code block is not a list item: neutralization leaves it untouched.
    '```\n- [ ] in code\n```',
]) {
    test(`tier-1 exact: ${JSON.stringify(md)}`, () => {
        assert.equal(roundTrip(md), md);
    });
}

// ─── tier 2: idempotence (roundTrip is stable on a second pass) ──────────────────────────────────

for (const md of [
    '- a\n\n- b', // loose list → tight
    'Title\n=====', // setext h1 → ATX
    'Sub\n-----', // setext h2 → ATX
    '***', // asterisk hr → ---
    '| a | b |\n|:--|--:|\n| 1 | 2 |', // table with alignment colons
    '| a \\| b | c |\n| --- | --- |\n| 1 | 2 |', // escaped pipe in a cell
    '| a \\\\\\| b | c |\n| --- | --- |\n| 1 | 2 |', // literal backslash + pipe in a cell
    '| a\\|b\\|c | d |\n| --- | --- |\n| 1 | 2 |', // adjacent escaped pipes in a cell
    '| `x|y` | z |\n| --- | --- |\n| 1 | 2 |', // pipe inside a code span in a cell
    '| [a\\|b](https://e.com) | z |\n| --- | --- |\n| 1 | 2 |', // escaped pipe inside a link
    '| *a\\|b* | z |\n| --- | --- |\n| 1 | 2 |', // escaped pipe inside emphasis
    '> - one\n> - two', // blockquote containing a list
    'a\r\nb\r\nc', // CRLF input
    '- [ ] task', // GFM task marker (unchecked)
    '- [x] done', // GFM task marker (checked)
    '- [ ] a\n- [x] b', // mixed task markers
    '- [ ] outer\n  - [x] inner', // nested task markers
    '- [ ] loose\n\n  second paragraph', // loose task item + continuation
    '- [ ] a\n\n  cont\n- [x] b', // mixed loose/tight task items
    '![a\\]b](https://example.com/a.png "cap")', // image: escaped ] in alt + title
    '![<b>x](https://e.com/y.png)', // image: <tag> in alt
    '![k](https://e.com/x.png "t<i>")', // image: <tag> in title
    '![a *b* c](https://e.com/z.png)', // image: emphasis chars in alt
]) {
    test(`tier-2 idempotent: ${JSON.stringify(md)}`, () => {
        const once = roundTrip(md);
        assert.equal(roundTrip(once), once);
    });
}

// ─── tier 3: behavior pinning (assert the actual, not the ideal) ─────────────────────────────────

test('tier-3: a bare URL opens and saves as text; an explicit link stays one', () => {
    assert.equal(roundTrip('https://example.com/aです'), 'https://example.com/aです');
    assert.equal(roundTrip('[https://e.com](https://e.com)'), '[https://e.com](https://e.com)');
});

test('typing or pasting a bare URL leaves it text; pasting one over a selection links the selection', () => {
    const e = makeEditor();
    for (const ch of 'https://e.com/aです ') {
        e.view.dispatch(e.state.tr.insertText(ch));
    }
    assert.equal(serializeMarkdown(e).trim(), 'https://e.com/aです');

    parseMarkdown(e, '');
    e.view.pasteText('see https://e.com/a here');
    assert.equal(serializeMarkdown(e).trim(), 'see https://e.com/a here');

    parseMarkdown(e, 'word');
    e.commands.selectAll();
    e.view.pasteText('https://e.com/a');
    assert.equal(serializeMarkdown(e).trim(), '[word](https://e.com/a)');

    // Text typed at a link's end extends its label.
    e.commands.setTextSelection(e.state.doc.content.size - 1);
    e.view.dispatch(e.state.tr.insertText('です'));
    assert.equal(serializeMarkdown(e).trim(), '[wordです](https://e.com/a)');
    e.destroy();
});

test('a label typed after linking an empty selection is linked whole', () => {
    const e = makeEditor();
    e.chain().insertContent('see ').setLink({ href: 'https://g.com' }).run();
    for (const ch of 'Google') {
        e.view.dispatch(e.state.tr.insertText(ch));
    }
    e.view.dispatch(e.state.tr.insertText('日本'));
    e.view.dispatch(e.state.tr.insertText('語'));
    assert.equal(serializeMarkdown(e).trim(), 'see [Google日本語](https://g.com)');
    e.destroy();
});

test('tier-3: hard break serializes as two trailing spaces (server soft_break = <br>)', () => {
    assert.equal(roundTrip('line1\nline2'), 'line1  \nline2');
});

test('tier-3: simple GFM table normalizes cell padding (demoted from tier-1)', () => {
    assert.equal(roundTrip('| A | B |\n| --- | --- |\n| 1 | 2 |'), '| A   | B   |\n| --- | --- |\n| 1   | 2   |');
});

test('tier-3: GFM task marker is kept as literal text (no TaskList node)', () => {
    // The doc keeps the marker verbatim (parsing must not drop it), and the server — which also has no
    // task-list extension — renders `- [ ] x` as the literal `[ ] x`.
    assert.equal(docText('- [ ] task'), '[ ] task');
    assert.equal(docText('- [x] done'), '[x] done');
    // Serialized form escapes the brackets (`- \[ \] task`); the server renders that and `- [ ] task`
    // to the identical visible `[ ] task` (verified against app/Support/MarkdownText.php), so escaping
    // is not content loss.
    assert.equal(roundTrip('- [ ] task'), '- \\[ \\] task');
    assert.equal(roundTrip('- [x] done'), '- \\[x\\] done');
});

test('lines that only look like a table with a pipe in code are not lost', () => {
    for (const md of ['text\n| `a|b` | c | d |\n|---|---|\n| 1 | 2 |\n\nend', '- cmd\n| `a|b` | count |\n|---|---|\n| `c` | show |\n- next\n\nend']) {
        const saved = roundTrip(md);
        for (const text of ['a', 'b', '---', md.startsWith('-') ? 'show' : '2', 'end']) {
            assert.ok(saved.includes(text), `${text} is missing from ${JSON.stringify(saved)}`);
        }
        assert.equal(roundTrip(saved), saved);
    }
});

test('the line after a table with a pipe in code is not lost', () => {
    for (const next of ['# next', '- next', '> next']) {
        assert.equal(roundTrip(`| \`a|b\` | c |\n|---|---|\n| 1 | 2 |\n${next}`), `| \`a\\|b\` | c   |\n| ------ | --- |\n| 1      | 2   |\n\n${next}`);
    }
    // A line of only a full-width space is a row, and is not read again as a paragraph.
    assert.ok(!roundTrip('| `a|b` | c |\n|---|---|\n| 1 | 2 |\n\u3000\n\nafter').includes('\u3000'));
});

test('tier-3: a task marker is kept as typed, capital X and a full-width space included', () => {
    for (const marker of ['[X]', '[\u3000]', '[\u00a0]']) {
        const [open, inside] = marker;
        assert.equal(docText(`- ${marker} task`), `${marker} task`);
        assert.equal(roundTrip(`- ${marker} task`), `- \\${open}${inside}\\] task`);
        assert.deepEqual(firstListItemParagraphs(`- ${marker} loose\n\n  second`), [`${marker} loose`, 'second']);
    }
});

test('tier-3: image source preserved, alt/title round-trip, syntax kept safe', () => {
    assert.equal(roundTrip('![alt](https://example.com/x.png)'), '![alt](https://example.com/x.png)');
    assert.equal(roundTrip('![alt](https://example.com/x.png "cap")'), '![alt](https://example.com/x.png "cap")');
    // An escaped `]` in the alt stays escaped, so it can't close the alt early and expose image syntax.
    assert.equal(roundTrip('![a\\]b](https://example.com/a.png "cap")'), '![a\\]b](https://example.com/a.png "cap")');
    // `<tag>` in the alt is entity-encoded (no raw `<tag`) — not exact, but the server renders
    // `![&lt;b&gt;x]` and `![<b>x]` to the identical visible alt (verified against MarkdownText.php).
    assert.equal(roundTrip('![<b>x](https://e.com/y.png)'), '![&lt;b&gt;x](https://e.com/y.png)');
});

test('tier-3: Japanese text adjacent to a URL', () => {
    assert.equal(roundTrip('日本語 https://example.com です'), '日本語 https://example.com です');
});

test('tier-3: non-http link schemes are preserved by the editor (server drops them on render)', () => {
    assert.equal(roundTrip('[m](mailto:a@b.com)'), '[m](mailto:a@b.com)');
    assert.equal(roundTrip('[j](javascript:alert(1))'), '[j](javascript:alert(1))');
    assert.equal(roundTrip('[r](/relative/path)'), '[r](/relative/path)');
});

test('tier-3: raw inline HTML stays literal, serialized as escaped entities', () => {
    assert.equal(roundTrip('<b>x</b>'), '&lt;b&gt;x&lt;/b&gt;');
    assert.equal(roundTrip('<strong>x</strong>'), '&lt;strong&gt;x&lt;/strong&gt;');
});

test('tier-3: escaped pipe in a table cell survives (structure + cell text preserved)', () => {
    const md = '| a \\| b | c |\n| --- | --- |\n| 1 | 2 |';
    assert.deepEqual(firstTableRowCells(md), ['a | b', 'c']);
    const once = roundTrip(md);
    // The serialized output re-parses to the SAME structure — so the server parses the same table
    // instead of degrading it to a paragraph — and is idempotent on a second pass.
    assert.deepEqual(firstTableRowCells(once), ['a | b', 'c']);
    assert.equal(roundTrip(once), once);
});

test('tier-3: literal backslash + pipe in a table cell survives (backslash-run parity)', () => {
    // Cell source `a \\\| b` = a literal backslash (`\\`) + a literal pipe (`\|`); server cell `a \| b`.
    const md = '| a \\\\\\| b | c |\n| --- | --- |\n| 1 | 2 |';
    assert.deepEqual(firstTableRowCells(md), ['a \\| b', 'c']);
    const once = roundTrip(md);
    assert.deepEqual(firstTableRowCells(once), ['a \\| b', 'c']);
    assert.equal(roundTrip(once), once);
});

test('tier-3: loose task item keeps the marker inside its first paragraph', () => {
    const md = '- [ ] loose\n\n  second paragraph';
    // The parsed item is 2 paragraphs with the marker in the first, which is what the server renders too.
    assert.deepEqual(firstListItemParagraphs(md), ['[ ] loose', 'second paragraph']);
    const once = roundTrip(md);
    assert.deepEqual(firstListItemParagraphs(once), ['[ ] loose', 'second paragraph']);
    assert.equal(roundTrip(once), once);
});

// ─── tier 4: no raw HTML in serialized output ────────────────────────────────────────────────────

const programmaticDocs: Array<[string, (e: Editor) => void]> = [
    ['bold', (e) => e.chain().insertContent('x').selectAll().toggleBold().run()],
    ['italic', (e) => e.chain().insertContent('x').selectAll().toggleItalic().run()],
    ['strike', (e) => e.chain().insertContent('x').selectAll().toggleStrike().run()],
    ['inline code', (e) => e.chain().insertContent('x').selectAll().toggleCode().run()],
    ['bullet list', (e) => e.chain().insertContent('x').toggleBulletList().run()],
    ['ordered list', (e) => e.chain().insertContent('x').toggleOrderedList().run()],
    ['blockquote', (e) => e.chain().insertContent('x').toggleBlockquote().run()],
    ['heading', (e) => e.chain().insertContent('x').toggleHeading({ level: 2 }).run()],
    ['code block', (e) => e.chain().insertContent('x').toggleCodeBlock().run()],
    ['link', (e) => e.chain().insertContent('x').selectAll().setLink({ href: 'https://x.com' }).run()],
    ['horizontal rule', (e) => e.chain().insertContent('x').setHorizontalRule().run()],
    ['table', (e) => e.chain().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run()],
];

for (const [name, build] of programmaticDocs) {
    test(`tier-4 no raw HTML (command: ${name})`, () => {
        const e = makeEditor();
        build(e);
        const md = serializeMarkdown(e);
        e.destroy();
        assert.ok(!hasRawHtmlTag(md), `unexpected raw tag in ${JSON.stringify(md)}`);
    });
}

for (const md of [
    '<b>x</b>',
    '<strong>x</strong>',
    'a <em>b</em> c',
    '![alt](https://example.com/x.png)',
    '![<b>x](https://e.com/y.png)', // <tag> in image alt
    '![k](https://e.com/x.png "t<i>")', // <tag> in image title
    '- [ ] task',
    '[j](javascript:alert(1))',
    'https://example.com',
]) {
    test(`tier-4 no raw HTML (parse path: ${JSON.stringify(md)})`, () => {
        assert.ok(!hasRawHtmlTag(roundTrip(md)), `unexpected raw tag from ${JSON.stringify(md)}`);
    });
}

// The server's side of each row is checked by tests/Unit/Support/EditorBareUrlSavesTest.php.
const bareUrlSaves = JSON.parse(readFileSync(new URL('./bare-url-saves.json', import.meta.url), 'utf8')) as {
    name: string;
    typed?: string;
    nodes?: JSONContent[];
    open?: string;
    saved: string;
}[];

for (const row of bareUrlSaves) {
    test(`bare URL save: ${row.name}`, () => {
        if (row.open !== undefined) {
            parseMarkdown(editor, row.open);
        } else {
            editor.commands.setContent(row.nodes ? { type: 'doc', content: [{ type: 'paragraph', content: row.nodes }] } : typedDoc(row.typed ?? ''));
        }
        assert.equal(serializeMarkdown(editor).trim(), row.saved);
    });
}

// The server's side of each row is checked by tests/Unit/Support/EditorEmphasisSavesTest.php.
const emphasisSaves = JSON.parse(readFileSync(new URL('./emphasis-saves.json', import.meta.url), 'utf8')) as {
    name: string;
    nodes?: JSONContent[];
    open?: string;
    saved: string;
}[];

for (const row of emphasisSaves) {
    test(`emphasis save: ${row.name}`, () => {
        if (row.open !== undefined) {
            parseMarkdown(editor, row.open);
        } else {
            editor.commands.setContent({ type: 'doc', content: [{ type: 'paragraph', content: row.nodes }] });
        }
        const opened = editor.getJSON();
        assert.equal(serializeMarkdown(editor).trim(), row.saved);
        assert.equal(roundTrip(row.saved), row.saved);
        assert.deepEqual(editor.getJSON(), opened);
    });
}

test('bold with brackets survives in a table cell, its padding measured without the internal marks', () => {
    assert.equal(roundTrip('| あ**「x」**い |\n| --- |\n| b |'), '| あ**「x」**い |\n| --------- |\n| b         |');
});

test('a link destination with a space or an unpaired parenthesis is saved so that it reads back', () => {
    assert.equal(roundTrip('[a](<https://e.com/a b)>)'), '[a](https://e.com/a%20b\\))');
    assert.equal(roundTrip('[a](https://e.com/a\\)b)'), '[a](https://e.com/a\\)b)');
    assert.equal(roundTrip('[a](https://e.com/a_(b))'), '[a](https://e.com/a_(b))');
});

// The server's side of each row is checked by tests/Unit/Support/EditorBlockSavesTest.php.
const blockSaves = JSON.parse(readFileSync(new URL('./block-saves.json', import.meta.url), 'utf8')) as {
    name: string;
    blocks?: JSONContent[];
    open?: string;
    saved: string;
}[];

for (const row of blockSaves) {
    test(`block save: ${row.name}`, () => {
        if (row.open !== undefined) {
            parseMarkdown(editor, row.open);
        } else {
            editor.commands.setContent({ type: 'doc', content: row.blocks });
        }
        assert.equal(serializeMarkdown(editor), row.saved);
        parseMarkdown(editor, row.saved);
        assert.equal(serializeMarkdown(editor), row.saved);
    });
}

/** Numbers between 0 and 1 that are the same at every run, so that a failure can be repeated. */
function seededRandom(seed: number): () => number {
    let state = seed;
    return () => {
        state = (state * 48271) % 2147483647;
        return state / 2147483647;
    };
}

test('text typed into any block opens again as the same text', () => {
    // prettier-ignore
    const pieces = [
        '東京', 'です。', 'abc', ' ', ' ', '\u3000', '\t', '1', '1.', '1. ', '12) ', '- ', '+ ', '* ', '-', '+', '*', '#', '# ', '## ', '> ', '=', '---', '===',
        '***', '```', '~~~', '|', '|---|', '\\', '`', '_', '**', '~~', '[', ']', '(', ')', '[x] ', '<b>', '</b>', '<br>', '<!-- x -->', '&amp;', '&#42;',
        'a.', 'i. ', '!', '![', '](', 'https://example.com/a_b', 'm(_ _)m', '>_<', '(*^_^*)', '\\(^o^)/', '5*3*2', 'snake_case_name', '👍',
    ];
    const random = seededRandom(1);
    const pick = <T,>(from: T[]): T => from[Math.floor(random() * from.length)]!;
    const some = <T,>(most: number, make: () => T): T[] => Array.from({ length: 1 + Math.floor(random() * most) }, make);
    const line = (): JSONContent[] => [{ type: 'text', text: some(5, () => pick(pieces)).join('') }];
    const paragraph = (): JSONContent => ({ type: 'paragraph', content: some(3, line).flatMap((text, i) => (i > 0 ? [{ type: 'hardBreak' }, ...text] : text)) });
    const row = (cell: string): JSONContent => ({ type: 'tableRow', content: [0, 1].map(() => ({ type: cell, content: [paragraph()] })) });
    const item = (depth: number) => (): JSONContent => ({ type: 'listItem', content: [paragraph(), ...(random() < 0.3 ? [block(depth - 1)] : [])] });
    const block = (depth: number): JSONContent => {
        const kind = depth > 0 ? Math.floor(random() * 10) : 0;
        switch (kind) {
            case 4:
                return { type: 'heading', attrs: { level: 1 + Math.floor(random() * 6) }, content: line() };
            case 5:
                return { type: 'bulletList', content: some(3, item(depth)) };
            case 6:
                return { type: 'orderedList', attrs: { start: Math.floor(random() * 12) }, content: some(3, item(depth)) };
            case 7:
                return { type: 'blockquote', content: some(2, () => block(depth - 1)) };
            case 8:
                return { type: 'codeBlock', content: [{ type: 'text', text: some(3, () => line()[0]!.text).join('\n') }] };
            case 9:
                return { type: 'table', content: [row('tableHeader'), row('tableCell')] };
            default:
                return paragraph();
        }
    };
    const shown = () => editor.getText().replace(/\s+/g, ' ').trim();

    for (let round = 0; round < 1500; round++) {
        const doc = { type: 'doc', content: some(3, () => block(2)) };
        editor.commands.setContent(doc);
        const typed = shown();
        const first = serializeMarkdown(editor);
        parseMarkdown(editor, first);
        assert.equal(shown(), typed, `round ${round}: ${JSON.stringify(first)}`);
        const second = serializeMarkdown(editor);
        parseMarkdown(editor, second);
        assert.equal(serializeMarkdown(editor), second, `round ${round}: ${JSON.stringify(first)}`);
    }
});

test('a body of many marks opens in reasonable time', () => {
    const started = performance.now();
    parseMarkdown(editor, 'a**b*c~~'.repeat(4000) + 'あ**「い」**'.repeat(2000));
    assert.ok(performance.now() - started < 10_000);
});
