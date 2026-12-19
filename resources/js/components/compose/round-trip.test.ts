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

/**
 * Trailing block separators the serializer appends carry no meaning, so the ends are trimmed; no
 * fixture here depends on edge whitespace.
 */
/** Text typed into the editor: a blank line starts a paragraph, a line break is a hard break. */
function typedDoc(text: string): JSONContent {
    const lines = (paragraph: string): JSONContent[] =>
        paragraph.split('\n').flatMap((line, i) => [...(i > 0 ? [{ type: 'hardBreak' }] : []), ...(line ? [{ type: 'text', text: line }] : [])]);
    return { type: 'doc', content: text.split('\n\n').map((paragraph) => ({ type: 'paragraph', content: lines(paragraph) })) };
}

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

test('tier-3: bare-URL autolink normalizes to an explicit link (server renders both identically)', () => {
    assert.equal(roundTrip('https://example.com'), '[https://example.com](https://example.com)');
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
    assert.equal(roundTrip('日本語 https://example.com です'), '日本語 [https://example.com](https://example.com) です');
});

// The server's cut: before the first non-ASCII character, or the authority left as text when the cut
// would point elsewhere.
for (const [md, saved] of [
    ['https://youtu.be/abcです', '[https://youtu.be/abc](https://youtu.be/abc)です'],
    // The server links a bare URL only after a space, a line start or an emphasis or parenthesis marker.
    ['（https://example.com）', '（https://example.com）'],
    ['動画はhttps://e.com/a\\_bです', '動画はhttps://e.com/a\\_bです'],
    ['https://ja.wikipedia.org/wiki/日本語', '[https://ja.wikipedia.org/wiki/](https://ja.wikipedia.org/wiki/)日本語'],
    ['https://example.comです', '[https://example.com](https://example.com)です'],
    ['www.example.comです', '[www.example.com](http://www.example.com)です'],
    ['https://openpne.jpでv4.0を公開', '[https://openpne.jp](https://openpne.jp)でv4.0を公開'],
    ['http://intranet/資料', '[http://intranet/](http://intranet/)資料'],
    ['https://example.com:8080/資料', '[https://example.com:8080/](https://example.com:8080/)資料'],
    ['https://e.com/a.です', '[https://e.com/a](https://e.com/a).です'],
    ['https://example.comで19:00から', '[https://example.com](https://example.com)で19:00から'],
    ['https://日本.jp', 'https://日本.jp'],
    ['https://www.例え.jp/', 'https://www.例え.jp/'],
    ['https://team.exampleあ@example.org/path', 'https://team.exampleあ@example.org/path'],
    ['https://user:pässword@example.org/', 'https://user:pässword@example.org/'],
    ['https://ユーザー@example.org/', 'https://ユーザー@example.org/'],
    ['https://example.comです:8080/x', 'https://example.comです:8080/x'],
    ['https://example.comです:8080?q=1', 'https://example.comです:8080?q=1'],
    ['https://example.comです:8080#f', 'https://example.comです:8080#f'],
    ['https://日本.jp/*x*', 'https://日本.jp/*x*'],
    ['https://example.com-東京.jp/', 'https://example.com-東京.jp/'],
    ['https://example.comです@田中さん', '[https://example.com](https://example.com)です@田中さん'],
    ['https://e.com/a_b_c', '[https://e.com/a\\_b\\_c](https://e.com/a_b_c)'],
    ['**https://e.com**/a', '[**https://e.com**](https://e.com)/a'],
    // Left as text, since league writes brackets in a link destination as `%5B` `%5D`, which breaks an IPv6 host.
    ['https://e.com/?a[]=1', 'https://e.com/?a[]=1'],
    ['https://[::1]/x', 'https://[::1]/x'],
    ['foo_bar@example.com', '[foo\\_bar@example.com](mailto:foo_bar@example.com)'],
] as const) {
    test(`tier-3: bare URL cut before non-ASCII: ${JSON.stringify(md)}`, () => {
        assert.equal(roundTrip(md), saved);
        assert.equal(roundTrip(saved), saved);
    });
}

function linkHrefs(): string[] {
    const hrefs: string[] = [];
    editor.state.doc.descendants((node) => {
        for (const mark of node.marks) {
            if (mark.type.name === 'link') {
                hrefs.push(String(mark.attrs.href));
            }
        }
    });
    return hrefs;
}

test('tier-3: a typed or pasted URL running into non-ASCII text is not autolinked', () => {
    for (const [url, hrefs] of [
        ['https://e.com/a', ['https://e.com/a']],
        ['https://e.com/aです', []],
        ['https://ja.wikipedia.org/wiki/日本語', []],
    ] as const) {
        editor.commands.setContent('');
        editor.commands.insertContent(`${url} `);
        assert.deepEqual(linkHrefs(), hrefs, `typed ${url}`);

        editor.commands.setContent('');
        editor.view.pasteText(url);
        assert.deepEqual(linkHrefs(), hrefs, `pasted ${url}`);
        assert.equal(editor.getText(), url);
    }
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

test('a line of URLs cut before Japanese, ending in punctuation, opens and saves without reading to its end per URL', () => {
    const started = performance.now();
    roundTrip(`${'https://a.b/あ*'.repeat(2000)}${'.'.repeat(800)}`);
    assert.ok(performance.now() - started < 3000);
});

/** The server's side of each row, and that a typed row reads back as typed, is checked by EditorBareUrlSavesTest. */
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
