/**
 * The editor schema equals the server Markdown sanitizer allowlist (app/Support/MarkdownText.php),
 * so nothing authored here is dropped on save (docs/internals/body-text.md, "`markdown` — two
 * independent safety belts"). Kept free of `@/` alias imports so the headless tests can load it
 * directly.
 */
import { Extension, Mark, Node } from '@tiptap/core';
import type {
    Editor,
    EditorOptions,
    Extensions,
    JSONContent,
    MarkdownParseHelpers,
    MarkdownRendererHelpers,
    MarkdownToken,
    RenderContext,
} from '@tiptap/core';
import { Markdown } from '@tiptap/markdown';
import type { MarkdownExtensionOptions } from '@tiptap/markdown';
import { Link } from '@tiptap/extension-link';
import { renderTableToMarkdown, Table, TableCell, TableHeader, TableRow } from '@tiptap/extension-table';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import type { Transaction } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';
import StarterKit from '@tiptap/starter-kit';
import { Marked, Tokenizer } from 'marked';
import type { Lexer, Tokens } from 'marked';
import { emphasisPairs, MARK_SEPARATOR, pendingMark, pendingTags, settleMarks } from './emphasis-delimiters.ts';
import type { EmphasisPair } from './emphasis-delimiters.ts';

/** marked's built-in list tokenizer, wrapped below to neutralise GFM task-item detection. */
// eslint-disable-next-line @typescript-eslint/unbound-method -- called below with the tokenizer as `this`
const originalListTokenizer = Tokenizer.prototype.list;

/** Reads a table with a `|` inside code, which marked alone would take for a column. */
const vendorTableTokenizer = Table.config.markdownTokenizer!;

// eslint-disable-next-line @typescript-eslint/unbound-method -- called below with the tokenizer as `this`
const originalInlineTextTokenizer = Tokenizer.prototype.inlineText;

// eslint-disable-next-line @typescript-eslint/unbound-method -- called below with the tokenizer as `this`
const originalFencesTokenizer = Tokenizer.prototype.fences;

/**
 * Textarea chrome (mirrors components/ui/textarea.tsx) applied to the ProseMirror editable —
 * except `block` where the textarea uses `flex`: on a contenteditable div, flex would lay the
 * child block nodes (paragraphs, lists) out in a row, so Enter never visibly breaks the line.
 */
const EDITOR_CONTENT_CLASS =
    'rich-body block min-h-24 w-full rounded-field border border-field-border bg-field px-3 py-2 text-base text-foreground shadow-sm transition-colors focus-visible:border-ring focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring aria-[invalid=true]:border-destructive aria-[invalid=true]:ring-2 aria-[invalid=true]:ring-destructive/30 md:text-sm';

/**
 * True only for an http/https URL — the sanitizer's link-scheme allowlist, enforced at authoring.
 */
function isHttpUrl(url: string): boolean {
    return /^https?:\/\//i.test(url);
}

/** The server's MarkdownUrlLinker::URL without backtracking into its possessive groups, its IPv6 host shortened and its path, query and fragment stopped where a range ends, as the server's UrlRangeTextParser::regex(). */
const URL_PATTERN = new RegExp(
    '^(?:(?:https?|ftp)://(?:(?:(?:[_.\\p{L}\\p{N}-]|%[0-9A-Fa-f]{2})+:)?(?:[_.\\p{L}\\p{N}-]|%[0-9A-Fa-f]{2})+@)?|www\\.)' +
        '(?:(?:(?=((?:xn--[a-z0-9-]+\\.)*))\\1xn--[a-z0-9-]+|(?:[\\p{L}\\p{N}\\p{S}\\p{M}_-]+\\.){1,127}[\\p{L}\\p{N}\\p{M}]+|[a-z0-9_-]+)\\.?' +
        '|\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}|\\[[0-9a-f:.]+\\])' +
        '(?::[0-9]+)?' +
        "(?:/(?:[\\p{L}\\p{N}\\-._!$&'()+,;=:@/]|~(?!~)|%[0-9A-Fa-f]{2})*)?" +
        "(?:\\?(?:[\\p{L}\\p{N}\\-._!$&'()+,;=:@/?]|~(?!~)|%[0-9A-Fa-f]{2})*)?" +
        "(?:#(?:[\\p{L}\\p{N}\\-._!$&'()+,;=:@/?]|~(?!~)|%[0-9A-Fa-f]{2})*)?",
    'iu',
);

/** The prefixes a URL range starts at, in any case. */
const URL_START = /^(?:https?|ftp):\/\//i;

/** Whether a URL range may start at `src` after the character `before` (none at the start of text), as on the server. */
function urlRangeMayStart(src: string, before: string | undefined): boolean {
    if (!URL_START.test(src)) {
        return false;
    }

    return before === undefined || !/^[A-Za-z]$/.test(before);
}

/** `src` with each `_` and `~` inside a URL range replaced by a letter, its length kept. */
function maskUrlRanges(src: string): string {
    let masked = '';
    let from = 0;
    for (const match of src.matchAll(new RegExp(URL_START.source.slice(1), 'gi'))) {
        if (match.index < from || !urlRangeMayStart(src.slice(match.index), src[match.index - 1])) {
            continue;
        }
        const end = match.index + urlRangeLength(src.slice(match.index));
        masked += src.slice(from, match.index) + src.slice(match.index, end).replace(/[_~]/g, 'a');
        from = end;
    }

    return masked + src.slice(from);
}

/**
 * The length of the URL range at the start of `src`, inside which `_` and `~` are text: it must
 * match the server's UrlRangeTextParser (docs/internals/body-text.md, "Bare URLs").
 */
function urlRangeLength(src: string): number {
    const match = URL_PATTERN.exec(src);
    if (!match) {
        return 0;
    }
    let url = match[0];
    const cut = url.search(new RegExp(`[*[\\]\`]|~~|${MARK_SEPARATOR}`));
    if (cut >= 0) {
        url = url.slice(0, cut);
    }

    return url.replace(/[?!.,:*_~]+$/, '').length;
}

/**
 * `&nbsp;`, `&copy;` and the like as numeric references, the only others the editor decodes: it would
 * show the rest as typed and save `&amp;nbsp;`, where the server shows the character. One that stands
 * for an ASCII character is left, as `&num;` would be saved as a `#` that starts a heading.
 */
function numericReferences(text: string): string {
    return text.replace(/&[A-Za-z][A-Za-z0-9]{1,31};/g, (reference) => {
        const decoder = document.createElement('textarea');
        decoder.innerHTML = reference;
        const decoded = decoder.value;

        // HTML reads `&copyright;` as `©right;`; Markdown knows only whole names, and none stands for text ending in `;`.
        return /^[\0-\x7F]/.test(decoded) || decoded.endsWith(';')
            ? reference
            : Array.from(decoded, (character) => `&#${character.codePointAt(0)};`).join('');
    });
}

const MAX_KEPT_TEXTS = 500;

/** Finds the emphasis at the start of `src` with the server's rule, from the text with links, code and escapes masked. */
function emphasisFinder() {
    // marked asks at every mark of a text, and again after reading what is inside one, so each text's pairs are kept.
    const pairsByText = new Map<string, { text: string; pairs: Map<number, EmphasisPair> }>();

    return (lexer: Lexer, src: string, masked: string) => {
        const at = masked.length - src.length;
        let read = pairsByText.get(masked);
        // Two texts that differ only in what is masked share a key.
        if (!read?.text.endsWith(src)) {
            if (pairsByText.size >= MAX_KEPT_TEXTS) {
                pairsByText.clear();
            }
            const text = masked.slice(0, at) + src;
            read = { text, pairs: emphasisPairs(masked, text) };
            pairsByText.set(masked, read);
        }
        const pair = read.pairs.get(at);
        if (!pair) {
            return undefined;
        }
        const raw = src.slice(0, pair.close + pair.width - at);
        const text = raw.slice(pair.width, -pair.width);

        return { width: pair.width, raw, text, tokens: lexer.inlineTokens(text) };
    };
}

/**
 * Never emits raw-HTML tokens: wherever `window.DOMParser` exists @tiptap/markdown would feed them
 * through each extension's parseHTML and turn `<strong>x</strong>` into bold, where the server
 * escapes it to literal text.
 */
function markdownParser(): NonNullable<MarkdownExtensionOptions['marked']> {
    const parser = new Marked();
    const findEmphasis = emphasisFinder();
    parser.use({
        hooks: {
            // emphasis scans ahead in the unparsed text, where a range's `_` and `~` would still pair.
            emStrongMask: maskUrlRanges,
        },
        // An extension, unlike url(), is also tried inside a link label, where the server reads the range too.
        extensions: [
            {
                name: 'table',
                level: 'block',
                // No `start`: marked ends a paragraph before a table by itself, and the vendor's search cuts the
                // first characters off a line that only looks like a table's head.
                tokenizer(src, tokens) {
                    const { lexer } = this;
                    const { top } = lexer.state;
                    const blockTokens = (lines: string) => {
                        const queued = lexer.inlineQueue.length;
                        const read = lexer.blockTokens(lines);
                        lexer.state.top = top;
                        const [table] = read;
                        if (table?.type === 'table') {
                            // The vendor counts the lines from it, and would take the next line for one of them.
                            table.raw = table.raw.replace(/\n+$/, '');
                        } else {
                            // The vendor drops what is no table. Left in the queue, it would take the text that marked
                            // then reads from these lines, and the text would be lost.
                            lexer.inlineQueue.length = queued;
                        }

                        return read as MarkdownToken[];
                    };

                    return vendorTableTokenizer.tokenize(src, tokens, {
                        blockTokens,
                        inlineTokens: (text) => lexer.inlineTokens(text),
                    }) as Tokens.Generic | undefined;
                },
            },
            {
                // A token no node reads, so the separator is not in the text a member edits.
                name: 'markSeparator',
                level: 'inline',
                start: (src) => src.indexOf(MARK_SEPARATOR),
                tokenizer: (src) => (src.startsWith(MARK_SEPARATOR) ? { type: 'markSeparator', raw: MARK_SEPARATOR } : undefined),
            },
            {
                name: 'urlRange',
                level: 'inline',
                // marked's own text rule stops only before a lowercase scheme.
                start: (src) => src.search(new RegExp(URL_START.source.slice(1), 'i')),
                tokenizer(src, tokens) {
                    const before = tokens.at(-1)?.raw.slice(-1) ?? (this.lexer.state.inLink ? '[' : undefined);
                    if (!urlRangeMayStart(src, before)) {
                        return undefined;
                    }
                    const length = urlRangeLength(src);
                    if (length === 0) {
                        return undefined;
                    }
                    // marked forgets the previous character after an extension's token, so its own text
                    // rule reads the last character and emphasis right after the range sees it.
                    const text = src.slice(0, length - Array.from(src.slice(0, length)).at(-1)!.length);

                    return { type: 'text', raw: text, text };
                },
            },
        ],
        tokenizer: {
            emStrong(src, masked) {
                const found = src.startsWith('~') ? undefined : findEmphasis(this.lexer, src, masked);
                if (!found) {
                    return undefined;
                }
                const { width, ...token } = found;

                return width === 2 ? { type: 'strong', ...token } : { type: 'em', ...token };
            },
            del(src, masked) {
                const found = src.startsWith('~') ? findEmphasis(this.lexer, src, masked) : undefined;

                return found && { type: 'del', raw: found.raw, text: found.text, tokens: found.tokens };
            },
            inlineText(src) {
                const token = originalInlineTextTokenizer.call(this, src);
                if (token) {
                    token.text = numericReferences(token.text);
                }
                return token;
            },
            fences(src) {
                const token = originalFencesTokenizer.call(this, src);
                // marked keeps the last line break of a block that ends in an empty line, which would add a line at every save.
                if (token?.text.endsWith('\n')) {
                    token.text = token.text.slice(0, -1);
                }
                return token;
            },
            html() {
                return undefined;
            },
            tag() {
                return undefined;
            },
            // The server decides which bare URL is a link (docs/internals/body-text.md, "Bare URLs").
            url() {
                return undefined;
            },
            // The server renders `- [ ] x` literally and the schema has no task node, so letting
            // marked strip the marker would lose it on the first save; done at the tokenizer, a
            // `[ ]` inside a code block is left alone.
            list(src) {
                const token = originalListTokenizer.call(this, src);
                if (token) {
                    for (const item of token.items) {
                        if (!item.task) {
                            continue;
                        }
                        item.task = false;
                        item.checked = false;
                        // As typed: marked also takes `[X]` and brackets around another kind of space for a marker.
                        const markerFor = ({ raw }: Pick<Tokens.Checkbox, 'raw'>): Tokens.Text => ({ type: 'text', raw, text: raw });
                        const checkboxIndex = item.tokens.findIndex((child) => child.type === 'checkbox');
                        if (checkboxIndex === -1) {
                            // marked >= 18.0.10 puts a loose item's checkbox inside the first block's
                            // inline tokens rather than beside it, so there is nothing to fold — swap it
                            // for the marker where it sits, in place for the same reason as below.
                            const first = item.tokens[0] as Tokens.Paragraph | Tokens.Text | undefined;
                            const inline = first && Array.isArray(first.tokens) ? first.tokens : undefined;
                            const nested = inline?.findIndex((child) => child.type === 'checkbox') ?? -1;
                            if (inline && nested !== -1) {
                                inline.splice(nested, 1, markerFor(inline[nested]!));
                            }
                            continue;
                        }
                        const marker = markerFor(item.tokens[checkboxIndex]!);
                        // Mutate the inline `tokens` array IN PLACE: marked's deferred inline pass
                        // holds a reference to it, so reassigning would drop the marker.
                        const content = item.tokens.find(
                            (child, index) => index > checkboxIndex && (child.type === 'paragraph' || child.type === 'text'),
                        ) as Tokens.Paragraph | Tokens.Text | undefined;
                        if (content && Array.isArray(content.tokens)) {
                            content.tokens.unshift(marker);
                            item.tokens = item.tokens.filter((child) => child.type !== 'checkbox');
                        } else {
                            // No following text (e.g. `- [ ]` alone): keep the marker as a literal sibling.
                            item.tokens = item.tokens.map((child) => (child.type === 'checkbox' ? marker : child));
                        }
                    }
                }
                return token;
            },
        },
    });
    // A private Marked instance is duck-compatible with how the manager uses `marked`
    // (lexer / setOptions / defaults); the option type additionally demands the module's static
    // surface the manager never touches.
    return parser as unknown as NonNullable<MarkdownExtensionOptions['marked']>;
}

/** The label of the image `raw` starts with, as written: marked gives it half unescaped, so escaping it again would add to it at every save. */
function imageLabel(raw: string): string {
    let depth = 0;
    for (let at = 1; at < raw.length; at++) {
        if (raw[at] === '\\') {
            at++;
        } else if (raw[at] === '`') {
            // A bracket in a code span is text; a run of backticks with no other of its length opens none.
            const run = /^`+/.exec(raw.slice(at))![0].length;
            const after = raw.slice(at + run);
            const close = Array.from(after.matchAll(/`+/g)).find(([marks]) => marks.length === run);
            at += run - 1 + (close ? close.index + run : 0);
        } else if (raw[at] === '[') {
            depth++;
        } else if (raw[at] === ']' && --depth === 0) {
            return raw.slice(2, at);
        }
    }

    return '';
}

/**
 * `<`/`>` become entities rather than backslash escapes: serialized output may carry no `<`
 * followed by a letter, escaped or not.
 */
function encodeAngleBrackets(label: string): string {
    return label.replace(/\\?([<>])|\\./g, (written, bracket?: string) => (bracket ? { '<': '&lt;', '>': '&gt;' }[bracket]! : written));
}

/**
 * Percent-encodes the characters that would otherwise force an angle-bracket destination, which
 * reads as a raw tag.
 */
function serializeImageDestination(src: string): string {
    return src
        .replace(/[\\()]/g, '\\$&')
        .replace(/</g, '%3C')
        .replace(/>/g, '%3E')
        .replace(/ /g, '%20');
}

/** Leaves a destination Markdown already reads whole as it is, balanced parentheses included. */
function serializeLinkDestination(href: string): string {
    let depth = 0;
    let balanced = true;
    for (const character of href) {
        depth += character === '(' ? 1 : character === ')' ? -1 : 0;
        balanced &&= depth >= 0;
    }

    return href
        .replace(balanced && depth === 0 ? /\\(?=[!-/:-@[-`{-~])/g : /[\\()]/g, '\\$&')
        .replace(/</g, '%3C')
        .replace(/>/g, '%3E')
        .replace(/\s/g, encodeURIComponent);
}

function serializeImageTitle(title: string): string {
    return ` "${title.replace(/[\\"]/g, '\\$&').replace(/</g, '&lt;').replace(/>/g, '&gt;')}"`;
}

/**
 * A pipe is unescaped only when preceded by an even-length run of backslashes, each pair being one
 * literal `\`. A lookbehind cannot tell that from an escaped backslash standing before a pipe.
 */
function escapeTableCellText(text: string): string {
    return text.replace(/(\\*)\|/g, (match, backslashes: string) =>
        backslashes.length % 2 === 0 ? `${backslashes}\\|` : match,
    );
}

/**
 * Preserves a Markdown image: with no Image extension the token would collapse to its alt text, so
 * this keeps the source and serialises back to `![alt](src)`.
 */
const MarkdownImage = Node.create({
    name: 'markdownImage',
    group: 'inline',
    inline: true,
    atom: true,

    addAttributes() {
        return {
            src: { default: '' },
            alt: { default: '' },
            label: { default: '' },
            title: { default: null },
        };
    },

    renderHTML({ node }) {
        const label = (node.attrs.alt as string) || (node.attrs.src as string);
        return ['span', { class: 'md-image-chip', title: node.attrs.src as string }, label];
    },

    markdownTokenName: 'image',

    parseMarkdown(token: MarkdownToken) {
        return {
            type: 'markdownImage',
            attrs: {
                src: (token.href as string | undefined) ?? '',
                alt: token.text ?? '',
                label: imageLabel(token.raw ?? ''),
                title: (token.title as string | null | undefined) ?? null,
            },
        };
    },

    renderMarkdown(node) {
        const label = encodeAngleBrackets((node.attrs?.label as string) ?? '');
        const src = serializeImageDestination((node.attrs?.src as string) ?? '');
        const title = node.attrs?.title ? serializeImageTitle(node.attrs.title as string) : '';
        return `![${label}](${src}${title})`;
    },
});

/**
 * The vendor serializer emits cell text verbatim, so a `|` inside a cell (valid input, written
 * `\|`) would be read as a column separator and collapse the table into a paragraph.
 */
const ComposeTable = Table.extend({
    // markdownParser() calls it, where the lexer is at hand. `undefined` would leave the vendor's in place.
    markdownTokenizer: null as unknown as undefined,
    renderMarkdown(node, helpers) {
        const escapingHelpers: MarkdownRendererHelpers = {
            ...helpers,
            // A line break becomes a space: a cell is one line, and the server shows the vendor's `<br>` as text.
            renderChildren: (nodes, ctx) => escapeTableCellText(settleMarks(helpers.renderChildren(nodes, ctx))).replace(/[ \t]*\n[ \t]*/g, ' '),
        };
        // The vendor's line breaks around the table would add empty lines beside another table at every save.
        return renderTableToMarkdown(node, escapingHelpers).trim();
    },
});

const heldSelectionKey = new PluginKey<boolean>('heldSelection');

/**
 * `blur()` clears the painted range although the selection survives in the editor state, so a UI
 * that blurs the editor on purpose paints the range itself. Held by the caller rather than on blur
 * alone: Chromium keeps the painted selection when focus moves to a button and drops it for a text
 * field.
 */
declare module '@tiptap/core' {
    interface Commands<ReturnType> {
        heldSelection: {
            /** Paint the current selection until focus returns or the caller releases it. */
            holdSelection: (held: boolean) => ReturnType;
        };
    }
}

const HeldSelection = Extension.create({
    name: 'heldSelection',

    addCommands() {
        return {
            holdSelection:
                (held: boolean) =>
                ({ tr, dispatch }: { tr: Transaction; dispatch?: (tr: Transaction) => void }) => {
                    dispatch?.(tr.setMeta(heldSelectionKey, held));
                    return true;
                },
        };
    },

    addProseMirrorPlugins() {
        return [
            new Plugin<boolean>({
                key: heldSelectionKey,
                state: {
                    init: () => false,
                    apply: (tr, held) => (tr.getMeta(heldSelectionKey) as boolean | undefined) ?? held,
                },
                props: {
                    decorations(state) {
                        if (state.selection.empty || !heldSelectionKey.getState(state)) {
                            return null;
                        }
                        const { from, to } = state.selection;
                        return DecorationSet.create(state.doc, [Decoration.inline(from, to, { class: 'held-selection' })]);
                    },
                    handleDOMEvents: {
                        // Focus returning ends the hold whoever set it; false leaves the event to
                        // ProseMirror's own handlers.
                        focus: (view) => {
                            if (heldSelectionKey.getState(view.state)) {
                                view.dispatch(view.state.tr.setMeta(heldSelectionKey, false));
                            }
                            return false;
                        },
                    },
                },
            }),
        ];
    },
});

/**
 * `again` reopens a mark that overlaps another where the first closed (bold `ab`, italic `bc`): the
 * vendor writes `<em>` there, which the server shows as text, and a second `*` would join the run beside it.
 */
const PENDING_MARKS: Record<string, { mark: string; again?: string }> = {
    bold: { mark: '**', again: '__' },
    italic: { mark: '*', again: '_' },
    strike: { mark: '~~' },
};

/** A line that opens a list, a heading, a rule or a heading's underline, or the row under a table's head. */
const BLOCK_START = /^(?:[-+](?=[ \t]|$)|#{1,6}(?=[ \t]|$)|\d{1,9}(?=[.)](?:[ \t]|$))|-+[ \t]*$|=+[ \t]*$|\|[ \t]*$|(?=.*-)[|:-][-|: \t]*$)/;

/**
 * Writes a paragraph so that the server reads no list, heading, code or table where the member typed
 * text. Spaces at the start of a line and breaks at either end draw nothing on the page, and would
 * make a code block or an empty list item.
 */
function escapeBlockStarts(markdown: string): string {
    const lines = markdown.split('\n').map((line) => line.replace(/^[ \t]+/, ''));
    while (lines.length > 1 && lines[0] === '') {
        lines.shift();
    }
    while (lines.length > 1 && lines.at(-1) === '') {
        lines.pop();
    }

    return lines.map((line) => line.replace(BLOCK_START, (start) => (/^\d/.test(start) ? `${start}\\` : `\\${start}`))).join('\n');
}

/** Writes a heading on its one line, where a line break would end it and a last run of `#` would be dropped. */
function headingLine(text: string): string {
    return text.replace(/[ \t]*\n/g, ' ').replace(/(^|[ \t])(#+[ \t]*)$/, '$1\\$2');
}

/** Fences `code` with a longer run than it holds, so that none of its lines closes the block. */
function fenced(code: string, language: string): string {
    // A backtick after a fence of backticks makes the line text.
    const mark = language.includes('`') ? '~' : '`';
    const longest = Math.max(2, ...Array.from(code.matchAll(/`+|~+/g), ([run]) => (run[0] === mark ? run.length : 0)));
    const fence = mark.repeat(longest + 1);

    return `${fence}${language}\n${code}\n${fence}`;
}

/** An empty paragraph where Markdown would otherwise read none; opening the body gives an empty paragraph back. */
const EMPTY_LINE = '&nbsp;';

/** The blocks of a list item as the schema takes them: its text always as a paragraph, and a paragraph first. */
function parseListItem(item: MarkdownToken, helpers: MarkdownParseHelpers): JSONContent {
    const tokens = (item.tokens ?? []).map((token) => (token.type === 'text' ? { ...token, type: 'paragraph' } : token));
    const content = (helpers.parseBlockChildren ?? helpers.parseChildren)(tokens);

    return { type: 'listItem', content: content[0]?.type === 'paragraph' ? content : [{ type: 'paragraph' }, ...content] };
}

/** A list item after its marker, every line after the first indented to the marker's width. */
function renderListItem(marker: string, blocks: string[], types: string[]): string {
    const [first = '', next] = blocks;
    let text = first;
    if (first === '' && next !== undefined) {
        // A block other than text may stand right after the marker, unless the two would read as a rule.
        const startsWithBlock = types[1] !== 'paragraph' && !/^[-*_ \t]*(?:\n|$)/.test(next);
        text = startsWithBlock ? '' : EMPTY_LINE;
    }
    blocks.slice(1).forEach((block, index) => {
        // Only a bullet list or one numbered from 1, whose first item is not empty, may follow text with no blank line.
        const tight = /List$/.test(types[index + 1]!) && /^(?:[-*]|1[.)]) +\S/.test(block);
        text += (text === '' ? '' : tight ? '\n' : '\n\n') + block;
    });

    return marker + text.replace(/\n(?!\n|$)/g, `\n${' '.repeat(marker.length)}`);
}

/** The lists written with the other marker, `*` or `1)`. */
const otherMarker = new WeakSet<JSONContent>();

/** The empty paragraph right after a list, which writes nothing that would end the list. */
const listBefore = new WeakMap<JSONContent, JSONContent>();

/** A list right after another of its kind takes the other marker, as the two would read as one list. */
function renderList(node: JSONContent, helpers: MarkdownRendererHelpers, context: RenderContext): string {
    const previous = listBefore.get(context.previousNode ?? {}) ?? context.previousNode;
    const other = previous?.type === node.type && !otherMarker.has(previous!);
    if (other) {
        otherMarker.add(node);
    }

    return (node.content ?? [])
        .map((item, index) => helpers.renderChild?.(item, index) ?? helpers.renderChildren([item]))
        .map((item) => (other ? item.replace(/^-/, '*').replace(/^(\d+)\./, '$1)') : item))
        .join('\n');
}

/** `extension` reading and writing Markdown as the server does, where the vendor's own way changes a body. */
function withServerBlocks(extension: Node): Node {
    switch (extension.name) {
        case 'paragraph':
            return extension.extend({
                renderMarkdown(node, helpers, context) {
                    if (!node.content?.length && /List$/.test(context.previousNode?.type ?? '')) {
                        listBefore.set(node, context.previousNode!);
                    }

                    return escapeBlockStarts(this.parent?.(node, helpers, context) ?? '');
                },
            });
        case 'heading':
            return extension.extend({
                renderMarkdown: (node, helpers) => `${'#'.repeat(node.attrs?.level as number)} ${headingLine(helpers.renderChildren(node.content ?? []))}`,
            });
        case 'codeBlock':
            return extension.extend({
                // The vendor drops a block whose fence is indented.
                parseMarkdown: (token, helpers) =>
                    helpers.createNode('codeBlock', { language: (token.lang as string | undefined) || null }, token.text ? [helpers.createTextNode(token.text)] : []),
                renderMarkdown: (node, helpers) => fenced(helpers.renderChildren(node.content ?? []), (node.attrs?.language as string | null) ?? ''),
            });
        case 'listItem':
            return extension.extend({
                parseMarkdown: parseListItem,
                renderMarkdown(node, helpers, context) {
                    const start = (context.meta?.parentAttrs as { start?: number } | undefined)?.start ?? 1;
                    const blocks = node.content ?? [];

                    return renderListItem(
                        context.parentType === 'orderedList' ? `${start + context.index}. ` : '- ',
                        blocks.map((block, index) => helpers.renderChild?.(block, index) ?? helpers.renderChildren([block])),
                        blocks.map((block) => block.type ?? ''),
                    );
                },
            });
        case 'bulletList':
            return extension.extend({ renderMarkdown: renderList });
        case 'orderedList':
            return extension.extend({
                renderMarkdown: renderList,
                // The vendor's own tokenizer also reads letters and Roman numerals as numbers, and loses text; marked's stands without it.
                markdownTokenizer: null as unknown as undefined,
                parseMarkdown: (token, helpers) =>
                    token.ordered
                        ? helpers.createNode('orderedList', { start: (token.start as number | undefined) ?? 1 }, helpers.parseChildren(token.items ?? []))
                        : [],
            });
        default:
            return extension;
    }
}

/** StarterKit with its emphasis marks written so that serializeMarkdown() can settle them. */
const ComposeStarterKit = StarterKit.extend({
    addExtensions() {
        return (this.parent?.() ?? []).map((extension) => {
            // The lowest-priority mark is written innermost: inside a code span another mark's characters are text.
            if (extension.name === 'code') {
                return extension.extend({ priority: 1 });
            }
            if (extension instanceof Node) {
                return withServerBlocks(extension);
            }
            const pending = PENDING_MARKS[extension.name];
            if (!pending || !(extension instanceof Mark)) {
                return extension;
            }

            return extension.extend({
                markdownOptions: pending.again ? { htmlReopen: pendingTags(pending.again) } : {},
                renderMarkdown: (node, helpers) => pendingMark(pending.mark, helpers.renderChildren(node)),
            });
        });
    },
});

/**
 * StarterKit already bundles Link and Underline: underline is dropped, having no Markdown form and
 * no allowlisted element, and links are restricted to http/https. HeldSelection is view-only, a
 * decoration rather than a schema entry.
 */
export function composeExtensions(): Extensions {
    return [
        ComposeStarterKit.configure({
            underline: false,
            link: false,
            // A trailing filler paragraph serialises as a stray blank line, breaking the round-trip;
            // the compose field has no use for the click-below affordance.
            trailingNode: false,
        }),
        // A typed or pasted bare URL stays text, as the server decides which is a link (docs/internals/body-text.md, "Bare URLs").
        Link.extend({
            // Link ties inclusive to autolink, so a label typed after setLink on an empty selection needs it pinned.
            inclusive: () => true,
            addPasteRules: () => [],
            renderMarkdown: (node, helpers) => {
                const title = node.attrs?.title ? serializeImageTitle(node.attrs.title as string) : '';

                return `[${helpers.renderChildren(node)}](${serializeLinkDestination((node.attrs?.href as string) ?? '')}${title})`;
            },
        }).configure({
            openOnClick: false,
            autolink: false,
            defaultProtocol: 'https',
            protocols: ['http', 'https'],
            // setLink only ever creates http/https links; a foreign scheme already in the Markdown
            // survives the parse and is dropped by the server on render.
            isAllowedUri: (url, ctx) => isHttpUrl(url) && ctx.defaultValidate(url),
            shouldAutoLink: (url) => isHttpUrl(url),
        }),
        ComposeTable.configure({ resizable: false }),
        TableRow,
        // One block per cell keeps every cell Markdown-serialisable (a table row is a single line).
        TableHeader.extend({ content: 'paragraph' }),
        TableCell.extend({ content: 'paragraph' }),
        MarkdownImage,
        Markdown.configure({
            marked: markdownParser(),
            // gfm = strikethrough + table (the server's GFM subset, its URL rule turned off above);
            // breaks = single newline → <br>, matching the server soft_break = "<br>".
            markedOptions: { gfm: true, breaks: true },
        }),
        HeldSelection,
    ];
}

/**
 * Exported so the component can push updated aria-* attributes into a live editor: the attributes
 * handed to createComposeEditorOptions are read only at construction. The explicit textbox role is
 * what permits aria-label/aria-required on a contenteditable, which has no implicit role.
 */
export function composeEditorAttributes(attributes?: Record<string, string>): Record<string, string> {
    return { class: EDITOR_CONTENT_CLASS, role: 'textbox', 'aria-multiline': 'true', ...attributes };
}

/** Parse Markdown into the editor without emitting an update (isolates the early-release API). */
export function parseMarkdown(editor: Editor, md: string): void {
    editor.commands.setContent(md, { contentType: 'markdown', emitUpdate: false });
}

/** Serialize the editor document back to Markdown (isolates the early-release API). */
export function serializeMarkdown(editor: Editor): string {
    return settleMarks(editor.getMarkdown());
}

/**
 * Shared by the React component and the headless tests, so the dirty-signal contract is exercised
 * against the production config.
 */
export function createComposeEditorOptions(opts: {
    initialMarkdown: string;
    onChange: (md: string) => void;
    attributes?: Record<string, string>;
}): Partial<EditorOptions> {
    const { initialMarkdown, onChange, attributes } = opts;

    return {
        extensions: composeExtensions(),
        content: initialMarkdown,
        contentType: 'markdown',
        editorProps: {
            attributes: composeEditorAttributes(attributes),
        },
        onUpdate: ({ editor, transaction }) => {
            // docChanged is the dirty signal for the host form; a bare selection move is not an edit.
            if (!transaction.docChanged) {
                return;
            }
            onChange(serializeMarkdown(editor));
        },
    };
}
