/**
 * The editor schema equals the server Markdown sanitizer allowlist (app/Support/MarkdownText.php),
 * so nothing authored here is dropped on save (docs/internals/body-text.md, "`markdown` — two
 * independent safety belts"). Kept free of `@/` alias imports so the headless tests can load it
 * directly.
 */
import { encodeHtmlEntities, Extension, Node } from '@tiptap/core';
import type { Editor, EditorOptions, Extensions, JSONContent, MarkdownRendererHelpers, MarkdownToken } from '@tiptap/core';
import { Markdown } from '@tiptap/markdown';
import type { MarkdownExtensionOptions } from '@tiptap/markdown';
import { renderTableToMarkdown, Table, TableCell, TableHeader, TableRow } from '@tiptap/extension-table';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import type { Transaction } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';
import StarterKit from '@tiptap/starter-kit';
import { Lexer, Marked, Tokenizer } from 'marked';
import type { Tokens } from 'marked';

/** marked's built-in list tokenizer, wrapped below to neutralise GFM task-item detection. */
const originalListTokenizer = Tokenizer.prototype.list;
const originalUrlTokenizer = Tokenizer.prototype.url;

const NON_ASCII = /[\u0080-\u{10FFFF}]/u;
// league's authority characters, since marked's range runs on to the next space; marked's ends at `<`.
const AUTHORITY_END = /[^\p{L}\p{N}\p{S}\p{M}\-_.:@%[\]]|[/?#<]/u;

function pairedParentheses(url: string): boolean {
    let depth = 0;
    for (const character of url) {
        depth += character === '(' ? 1 : character === ')' ? -1 : 0;
        if (depth < 0) {
            return false;
        }
    }
    return depth === 0;
}

/** Shrinks marked's bare URL holding non-ASCII text to the server's link (docs/internals/body-text.md, "Bare URLs"). */
function cutBareUrl(token: Tokens.Link): Tokens.Link | Tokens.Text {
    const raw = token.raw;
    const nonAscii = raw.search(NON_ASCII);
    if (nonAscii < 0 || token.href.startsWith('mailto:')) {
        return token;
    }
    // league's URL ends at a backslash, which marked reads on past, and nothing is refused there.
    const backslash = raw.indexOf('\\');
    const escaped = backslash >= 0 && backslash < nonAscii;
    const cutAt = escaped ? backslash : nonAscii;

    const start = /^www\./i.test(raw) ? 0 : raw.indexOf('://') + 3;
    const length = raw.slice(start).search(AUTHORITY_END);
    const authorityEnd = length < 0 ? raw.length : start + length;
    const at = raw.slice(start, authorityEnd).lastIndexOf('@');
    const hostStart = at < 0 ? start : start + at + 1;
    let cut = raw.slice(0, cutAt).replace(/[?!.,:*_~]+$/, '');
    const entity = /&[A-Za-z0-9]+;$/.exec(cut);
    if (entity && entity.index > 0) {
        cut = cut.slice(0, entity.index);
    }
    const unmatched = cut.split(')').length - cut.split('(').length;
    if (cut.endsWith(')') && unmatched > 0) {
        cut = cut.slice(0, -unmatched);
    }

    // As on the server: a cut in the authority kept only after a letter or digit, which trimming leaves alone.
    const pointsElsewhere =
        !escaped &&
        cutAt < authorityEnd &&
        (cutAt <= hostStart ||
            !/[A-Za-z0-9]/.test(raw[cutAt - 1] ?? '') ||
            ('/?#'.includes(raw[authorityEnd] ?? ' ') && /:\d+$/.test(raw.slice(cutAt, authorityEnd))));
    if (pointsElsewhere) {
        const text = raw.slice(0, authorityEnd);
        return { type: 'text', raw: text, text };
    }

    // Saved as `[cut](cut)`, a link whose parentheses do not pair would end early when read back.
    if (!pairedParentheses(cut)) {
        return { type: 'text', raw: cut, text: cut };
    }
    const prefix = token.href.slice(0, token.href.length - raw.length);
    return { ...token, raw: cut, text: cut, href: prefix + cut, tokens: [{ type: 'text', raw: cut, text: cut }] };
}

/** marked's GFM bare URL up to its host, which its rule then extends to the next space or `<`. */
const URL_START = /^(?:(?:[hH][tT][tT][pP][sS]?|[fF][tT][pP]):\/\/|www\.)(?:[a-zA-Z0-9-]+\.?)+/;

/**
 * marked's bare URL at the start of src, cut as the server cuts it. One holding non-ASCII text is read
 * only as far as the cut looks, since marked would read and backpedal to the end of the line for each.
 */
function readBareUrl(tokenizer: Tokenizer, src: string): Tokens.Link | Tokens.Text | undefined {
    const host = URL_START.exec(src);
    const stop = host ? src.slice(host[0].length).search(/[\s<]|[\u0080-\u{10FFFF}]/u) : -1;
    if (!host || stop < 0 || !NON_ASCII.test(src.charAt(host[0].length + stop))) {
        const token = originalUrlTokenizer.call(tokenizer, src);
        return token ? cutBareUrl(token) : token;
    }

    const start = host[0].startsWith('www.') ? 0 : src.indexOf('://') + 3;
    const length = src.slice(start).search(AUTHORITY_END);
    const end = Math.max(host[0].length + stop, length < 0 ? src.length : start + length) + 1;
    const raw = src.slice(0, end);
    const href = start === 0 ? `http://${raw}` : raw;
    return cutBareUrl({ type: 'link', raw, text: raw, href, tokens: [{ type: 'text', raw, text: raw }] });
}

const urlTokenizer = new Tokenizer();
// The Lexer gives the tokenizer the GFM rules the editor reads with.
new Lexer({ gfm: true, breaks: true, tokenizer: urlTokenizer });

/** league's UrlAutolinkParser::ALLOWED_AFTER: the server links a bare URL only after one of these. */
const URL_MAY_FOLLOW = new Set(['', ' ', '\t', '\n', '\v', '\f', '\r', '*', '_', '~', '(']);

/**
 * Splits plain text into the parts the server reads as a bare URL (as the editor reads them on open)
 * and the rest. A URL part stops at a `\` or backquote, where league's URL ends however it is written.
 */
function bareUrlParts(text: string, before: string | null): { text: string; url: boolean }[] {
    const parts: { text: string; url: boolean }[] = [];
    let from = 0;
    for (let i = 0; i < text.length; i++) {
        const previous = i === 0 ? before : (text[i - 1] ?? '');
        if (previous === null || !URL_MAY_FOLLOW.has(previous) || !/^(?:https?:\/\/|ftp:\/\/|www\.)/i.test(text.slice(i, i + 8))) {
            continue;
        }
        const token = readBareUrl(urlTokenizer, text.slice(i));
        if (!token || (token.type === 'link' && token.href.startsWith('mailto:'))) {
            continue;
        }
        const read = token.raw;
        const end = i + (read.search(/[\\`]/) < 0 ? read.length : read.search(/[\\`]/));
        if (end > i) {
            parts.push({ text: text.slice(from, i), url: false }, { text: text.slice(i, end), url: true });
            from = end;
            i = end - 1;
        }
    }
    parts.push({ text: text.slice(from), url: false });
    return parts;
}

const EMPHASIS_MARKS = new Set(['bold', 'italic', 'strike']);

/**
 * The source character before a text node; '' where only emphasis delimiters, whitespace or the line
 * start can stand there, and null where it is unknown.
 */
function characterBefore(node: JSONContent, parent: JSONContent | undefined): string | null {
    const siblings = parent?.content ?? [];
    const index = siblings.indexOf(node);
    if (index <= 0) {
        return index === 0 ? '' : null;
    }
    const previous = siblings[index - 1];
    if (previous?.type === 'hardBreak') {
        return '\n';
    }
    if (previous?.type !== 'text') {
        return null;
    }
    const before = (previous.marks ?? []).map((mark) => JSON.stringify(mark));
    const here = (node.marks ?? []).map((mark) => JSON.stringify(mark));
    const changed = [...before.filter((mark) => !here.includes(mark)), ...here.filter((mark) => !before.includes(mark))];
    if (changed.length === 0) {
        return (previous.text ?? '').slice(-1);
    }
    return changed.every((mark) => EMPHASIS_MARKS.has(JSON.parse(mark).type)) ? '' : null;
}

/**
 * Leaves a bare URL in plain text unescaped, since the server ends a bare URL at a backslash and
 * `https://e.com/a\_bです` would link `/a`; elsewhere the text is escaped as @tiptap/markdown escapes it.
 */
const BareUrlMarkdown = Markdown.extend({
    onBeforeCreate(event) {
        this.parent?.(event);
        const manager = this.editor.markdown as unknown as {
            encodeTextForMarkdown(text: string, node: JSONContent, parent?: JSONContent): string;
            escapeMarkdownSyntax(text: string): string;
        };
        const encode = manager.encodeTextForMarkdown.bind(manager);
        manager.encodeTextForMarkdown = (text, node, parent) => {
            const marked = (node.marks ?? []).some((mark) => mark.type === 'link' || mark.type === 'code');
            if (marked || parent?.type === 'codeBlock' || !/(?:https?|ftp):\/\/|www\./i.test(text)) {
                return encode(text, node, parent);
            }
            return bareUrlParts(text, characterBefore(node, parent))
                .map((part) => (part.url ? encodeHtmlEntities(part.text) : encode(part.text, node, parent)))
                .join('');
        };
    },
});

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

/**
 * Never emits raw-HTML tokens: wherever `window.DOMParser` exists @tiptap/markdown would feed them
 * through each extension's parseHTML and turn `<strong>x</strong>` into bold, where the server
 * escapes it to literal text.
 */
function markdownParser(): NonNullable<MarkdownExtensionOptions['marked']> {
    const parser = new Marked();
    parser.use({
        tokenizer: {
            url(src) {
                // marked's inline lexer takes any token with a `raw` here and reads on after it.
                return readBareUrl(this, src) as Tokens.Link | undefined;
            },
            html() {
                return undefined;
            },
            tag() {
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
                        const marker: Tokens.Text = {
                            type: 'text',
                            raw: item.checked ? '[x] ' : '[ ] ',
                            text: item.checked ? '[x] ' : '[ ] ',
                        };
                        item.task = false;
                        item.checked = false;
                        const checkboxIndex = item.tokens.findIndex((child) => child.type === 'checkbox');
                        if (checkboxIndex === -1) {
                            // marked >= 18.0.10 puts a loose item's checkbox inside the first block's
                            // inline tokens rather than beside it, so there is nothing to fold — swap it
                            // for the marker where it sits, in place for the same reason as below.
                            const first = item.tokens[0] as Tokens.Paragraph | Tokens.Text | undefined;
                            const inline = first && Array.isArray(first.tokens) ? first.tokens : undefined;
                            const nested = inline?.findIndex((child) => child.type === 'checkbox') ?? -1;
                            if (inline && nested !== -1) {
                                inline.splice(nested, 1, marker);
                            }
                            continue;
                        }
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

/**
 * `<`/`>` become entities rather than backslash escapes: serialized output may carry no `<`
 * followed by a letter, escaped or not.
 */
function escapeImageAlt(alt: string): string {
    return alt.replace(/[\\`[\]]/g, '\\$&').replace(/</g, '&lt;').replace(/>/g, '&gt;');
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
            attrs: { src: token.href ?? '', alt: token.text ?? '', title: token.title ?? null },
        };
    },

    renderMarkdown(node) {
        const alt = escapeImageAlt((node.attrs?.alt as string) ?? '');
        const src = serializeImageDestination((node.attrs?.src as string) ?? '');
        const title = node.attrs?.title ? serializeImageTitle(node.attrs.title as string) : '';
        return `![${alt}](${src}${title})`;
    },
});

/**
 * The vendor serializer emits cell text verbatim, so a `|` inside a cell (valid input, written
 * `\|`) would be read as a column separator and collapse the table into a paragraph.
 */
const ComposeTable = Table.extend({
    renderMarkdown(node, helpers) {
        const escapingHelpers: MarkdownRendererHelpers = {
            ...helpers,
            renderChildren: (nodes, ctx) => escapeTableCellText(helpers.renderChildren(nodes, ctx)),
        };
        return renderTableToMarkdown(node, escapingHelpers);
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
 * StarterKit already bundles Link and Underline: underline is dropped, having no Markdown form and
 * no allowlisted element, and links are restricted to http/https. HeldSelection is view-only, a
 * decoration rather than a schema entry.
 */
export function composeExtensions(): Extensions {
    return [
        StarterKit.configure({
            underline: false,
            link: {
                openOnClick: false,
                autolink: true,
                defaultProtocol: 'https',
                protocols: ['http', 'https'],
                // setLink and autolink only ever create http/https links; a foreign scheme already
                // in the Markdown survives the parse and is dropped by the server on render.
                isAllowedUri: (url, ctx) => isHttpUrl(url) && ctx.defaultValidate(url),
                // Typed or pasted, a URL running into non-ASCII text is left for the server's cut on save.
                shouldAutoLink: (url) => isHttpUrl(url) && !NON_ASCII.test(url),
            },
            // A trailing filler paragraph serialises as a stray blank line, breaking the round-trip;
            // the compose field has no use for the click-below affordance.
            trailingNode: false,
        }),
        ComposeTable.configure({ resizable: false }),
        TableRow,
        // One block per cell keeps every cell Markdown-serialisable (a table row is a single line).
        TableHeader.extend({ content: 'paragraph' }),
        TableCell.extend({ content: 'paragraph' }),
        MarkdownImage,
        BareUrlMarkdown.configure({
            marked: markdownParser(),
            // gfm = autolink + strikethrough + table (the server's GFM subset); breaks = single
            // newline → <br>, matching the server soft_break = "<br>".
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
    return editor.getMarkdown();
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
