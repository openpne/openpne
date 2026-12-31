# Body text & formats

The shared body components render user-entered text (diary, group topic/event, message, timeline,
comments, profile free text) instead of each call site escaping it. On the server that is the
`BodyRenderer` dispatch; on the Modern client a plain body renders through the `UserText`/`linkify` pair
(kept in lockstep with the server's plain renderer). The format is carried per record in a `format`
column on `diaries`, `group_topics`, and `group_events` (other bodies are plain-only and carry no
column). [`BodyFormat`](../../app/Support/BodyFormat.php) is the enum;
[`BodyRenderer`](../../app/Support/BodyRenderer.php) maps a format to a renderer (`render`, `excerpt`,
and `plainText` for text/plain mail). Modern styles a body with the `.rich-body` block in
[`app.css`](../../resources/css/app.css) and Classic a Markdown body (`.markdownBody`) with
[`markdown-body-style`](../../resources/views/partials/markdown-body-style.blade.php); the OpenPNE 3
skin CSS itself is not edited.

## Render authority is the server

A plain body still renders client-side on the Modern surface
([`user-text.tsx`](../../resources/js/components/user-text.tsx) +
[`linkify.ts`](../../resources/js/lib/linkify.ts), kept in lockstep with `BodyText`) — React
escapes it, so no trusted HTML crosses the wire. For any non-plain format the **server** renders:
serializers expose `bodyHtml` (always `null` for plain), and
[`RichBody`](../../resources/js/components/rich-body.tsx) sets it as HTML.
Classic prints the same `BodyRenderer` output raw through
[`<x-user-text>`](../../resources/views/components/user-text.blade.php). `bodyHtml` must never be
assembled from client input.

A body carrying **entities** — today the timeline's `@mention` ranges — renders one level up through
the same arrangement: [`EntityText`](../../app/Support/EntityText.php) on the server,
[`entity-split.ts`](../../resources/js/lib/entity-split.ts) on the client, each delegating the text
*between* entities to `BodyText` / `linkify` and each held to the same lockstep discipline (one
shared case table, pinned on both sides). Entities add no `bodyHtml`: the ranges travel to Modern as
data and the client links them. See [timeline.md](timeline.md).

## Where a link opens

A link to another site opens a new tab — `target="_blank"`, `rel="noopener noreferrer nofollow"`
— and says so to assistive technology with a visually hidden "Opens in a new tab" inside the link,
drawn by CSS from `data-new-tab-notice` so that copying the text does not carry it.
A link to this site navigates in place: a bare anchor in server-rendered HTML, the Inertia router on
Modern. [`LinkTarget`](../../app/Support/LinkTarget.php) decides on the server by host and port
against `app.url`, reading the URL as a browser does, so a link is only ever un-hardened when the
browser will really stay here. The path does not decide: the same host is this
site's server. [`link-target.ts`](../../resources/js/lib/link-target.ts) decides on the client.
[`BodyLink`](../../resources/js/components/body-link.tsx) is the Modern component, and `RichBody`
applies the same rule on click to the bare anchors the server left in `bodyHtml`; a page of ours that
answers without an Inertia page is loaded outright rather than shown as the router's error
overlay, a refusal is said in the error dialog, and a link under `BYTES_SEGMENTS` is left to the browser.
In the compose preview every link opens a new tab and says so (`OwnLinksOpen`),
so a click there cannot take the draft with it. The rule covers every body
format, link cards and operator banners;
[`LinkTargetProducersTest`](../../tests/Feature/Architecture/LinkTargetProducersTest.php) names the
other files that may open a new tab.
Classic carries its own `.sr-only` and notice rules in the layout, since the OpenPNE 3 skin has none.

## `op3` — migration-only, frozen

The upgrade tags every migrated diary body `op3`; `Op3Text` ports OpenPNE 3's PC-mode
decoration (`<op:*>` tags → `span.op_*`, colors validated `#RRGGBB`, sizes clamped 1–7,
unbalanced tags closed). Its architecture is a tokenizer: op tags (raw and entity-escaped
forms) are cut out of the raw stored body first, and only the text between them goes through
the shared escape/autolink/nl2br. Escaping the whole body first would corrupt entity-stored
tags, and autolinking after span generation would double-escape URL ampersands. Intentional
deltas from OpenPNE 3, pinned by [`Op3TextTest`](../../tests/Unit/Support/Op3TextTest.php):

- **Text tokens are HTML-escaped here** (`ENT_QUOTES`). OpenPNE 3's `toHtml` did not escape; it
  relied on the template having escaped the whole body with `ESC_SPECIALCHARS` first, then
  converted the entity-encoded tags back. For a raw-stored body the two orders are equivalent, and
  this renderer is XSS-safe on its own: a literal `<b>` or `<script>` stays escaped text, and a
  quote in text renders `&quot;` where the OpenPNE 3 unit test's semi-escaped inputs showed a bare
  `"`.
- **A close tag with no open span is dropped**, where OpenPNE 3 emitted an orphan `</span>`, so the
  fragment stays balanced for `dangerouslySetInnerHTML`. Unclosed opens are still auto-closed at
  the end (`htmlTagFollowup`).

`op3` is never authorable: Store/Update requests validate `format` ∈ `plain|markdown`, and the
update actions additionally refuse to change an op3 row's format regardless of input. The
compose forms render **no** format field for an op3 record (an absent field preserves the
stored format) — only a note that the entry keeps its OpenPNE 3 formatting.

## `markdown` — two independent safety belts

[`MarkdownText`](../../app/Support/MarkdownText.php) renders CommonMark plus a GFM subset with raw
HTML escaped and unsafe link schemes refused, then pipes the result through a symfony/html-sanitizer
allowlist. The bound on input size lives upstream of the pipeline: the markdown-capable body rules
(diary/topic/event) and the preview cap the **raw** input at the TEXT column's 65,535 bytes
([`MaxBytes`](../../app/Rules/MaxBytes.php) — bytes, not characters). Plain-only bodies keep their
own rules (timeline stays `max:140` characters, chat a character cap of its own). A stored value past
the byte cap, which only SQLite can hold, still renders and is refused on save until shortened.

The compose forms post `format=plain|markdown`. The Classic form drives it from a checkbox paired
with a hidden `format=plain` field, because an unchecked checkbox posts nothing and an absent field
means "keep the stored format" on update. The Modern forms show a live preview through
`POST /compose/preview` ([`PreviewController`](../../app/Features/Compose/PreviewController.php)).
The rich editor's schema
([`editor-extensions.ts`](../../resources/js/components/compose/editor-extensions.ts)) equals the
sanitizer allowlist, so nothing authored there is dropped on save.

### Bare URLs

The server alone decides which bare URL in a Markdown body is a link: the rich editor saves a URL
as the text it is, with no link syntax.
[`MarkdownUrlLinker`](../../app/Support/MarkdownUrlLinker.php) reads URLs after league has parsed
the Markdown, so a URL the editor saved with `\_` or `&amp;` is read as the reader sees it. It
reads each block's visible text, through emphasis, strikethrough and link labels, and links a URL
only when one text node outside a link holds it whole; a URL that a node edge splits is not linked,
since linking the part before the edge would point at an address the member did not write.

While league parses, [`UrlRangeTextParser`](../../app/Support/UrlRangeTextParser.php) reads `_`
and `~` inside a URL's range as text, so a hand-written `https://x.com/_name_` cannot pair with a mark
before or after it. A range starts at `http://`, `https://` or `ftp://` in any case, and
is the server's URL pattern ended before the first `*`, `` ` ``, `~~`, `[` or `]`, so the editor's own
emphasis beside a URL, a code span and a link in a query still parse. `*` is not part of the range: a
URL's lone `*` may pair with a later one, and a URL holding a `*` pair (`https://e.com/a*b*c`) shows
as text; `<https://…>` or escaping links it.

The editor reads the same ranges when it opens a body, so that opening and saving keeps how the server
reads them: the `urlRange` extension in `editor-extensions.ts` starts one where `UrlRangeTextParser`
does, link labels included, and the `emStrongMask` hook hides a range's `_` and `~` from
marked's emphasis, which scans ahead in the text with only escapes, code, links, tags and autolinks hidden. The shared table `bare-url-saves.json` pins the
shapes.

Only a URL with a scheme links, in a Markdown, plain or OpenPNE 3 body: a bare `www.` host and a mail
address stay text, as nobody chose to link them and the rules for where they start kept linking text
that was not one. The URL pattern and the trailing rules are the ones league's `UrlAutolinkParser` had
in 2.10.12, held in `MarkdownUrlLinker` so that a league release does not move the links in saved
bodies. Where a URL may start is `BodyText`'s rule for a plain body: not straight after an ASCII
letter, digit or `_` in the same text node, so a URL right after Japanese (`こちらhttps://…`) or after
markup, which ends a text node (`` `x`https://… ``, `[a](b)https://…`, `**a**https://…`,
`_https://…_`), links. Japanese prose runs straight
on from a URL with no space, and the pattern takes any letter into the path, so
`https://youtu.be/abcです` would link a page that does not exist: a URL ends before its first non-ASCII
character, as `BodyText` does, then the trailing rules apply once more. When the run of URL
characters ends at that character after a `/`, `?` or `#`, the pattern reads only up to it and the text
after the cut is read for URLs again; otherwise the URL is read whole, and a URL whose prefix lies
inside what it read is not linked (`https://日本.jp/aとhttps://b.com` links nothing).

The cut may leave a shorter host (`https://example.com東京.jp/` links `https://example.com`) or drop
a port with no path after it. Three cuts inside the authority are refused instead, since each would
link something the member did not write: inside the userinfo, after anything but a letter or digit,
and before a port with a path, query or fragment after it. A refused URL leaves its authority as
text.

A plain or OpenPNE 3 body refuses other cuts: with no path in the URL, one straight after a `.`, `-`,
`_` or `@` that a host label goes on from (`https://www.例え.jp/`, `https://user@日本.jp`). A mail address or a time later in an
unspaced sentence (`https://example.comの窓口はinfo@example.jp`) looks like userinfo or a port, so a
cut after a letter or digit still links.

### Emphasis beside Japanese

CommonMark tells an opening mark from a closing one by the spaces around a word, which Japanese does
not write: by its rule `これは**「重要」**です` is text, since each `**` has punctuation on one side and
a letter on the other. [`CjkEmphasisParser`](../../app/Support/CjkEmphasisParser.php) lets such a run
open before punctuation, or close after it, when a Japanese, Chinese or Korean character stands on
either side. It departs from CommonMark no further than that:

- Only `**`. A single `*`, a `~` and a `~~` are common as signs in prose (`価格*（税込）`, `3日~（金）`,
  `楽しかった~~！`), and pairing two of them would remove both from the page. For the same reason a `~`
  beside a `*` counts as the punctuation it is, not as league's strikethrough extension reads it
  ([`StrikethroughDelimiters`](../../app/Support/StrikethroughDelimiters.php)).
- A run does not open before a closing bracket, comma or full stop, nor close after an opening
  bracket or quotation mark, so `価格**、送料**、` stays text.
- A `**` written as a sign right before an opening bracket (`価格**（税込）は**重要**です`) does open, and
  pairs with the next mark: nothing beside it tells it from `これは**「重要」と言う**ことです`. One
  escaped, as the editor saves it, does not.
- With Latin text on both sides (`a**(b)**c`) CommonMark's rule stands.

The editor finds emphasis with its own copy of the whole rule,
[`emphasis-delimiters.ts`](../../resources/js/components/compose/emphasis-delimiters.ts), in place of
marked's, so that it opens what the server shows. When it saves a mark that would still read as text,
it writes the separator `&#8288;` outside the mark (bold `/a` after `abc` is `abc&#8288;**/a**`), whose
`&` or `;` counts as punctuation. The words beside the mark stay as written, since a search reads the
stored body. [`MarkSeparatorParser`](../../app/Support/MarkSeparatorParser.php) and the editor drop the
separator as they read a body, so it is in no page, excerpt or mail, and a member's search does not match it. It
does show, like the marks themselves, where a body is edited as Markdown source: taken out there, the
mark beside it would read as text once saved. The shared table
`emphasis-saves.json` pins both sides.

A body the editor saved while it read such bold as text holds `\*\*「重要」\*\*`, which nothing
tells from asterisks a member meant, so it stays text until its author sets the bold again.

### Authoring: the input method

Modern presents one member-facing choice — the **input method**, behind the `…` on the body label
row — rather than the `mode × format` pair behind it. Its three values are exactly the three valid
states, and are also what
[`PreferenceKey::ComposeEditor`](../../app/Support/PreferenceKey.php) remembers.

Only an explicit pick persists the choice; opening a form never does. A `plain` record always opens
unformatted (never silently reparsed as Markdown) and an `op3` record gets no control at all. Moving
a stored record across `plain` ⇄ `markdown` is confirmed first, since it changes how the same bytes
render. Resolution and the transitions are
[`editor-mode.ts`](../../resources/js/components/compose/editor-mode.ts); the shared block is
[`BodyField`](../../resources/js/components/compose/body-field.tsx).

The toolbar's paperclip opens the file input of the same form (`attachmentsId`). A picture goes with
the entry as an attachment and never into the text, whatever button it was picked with.

An untouched body submits its form value unchanged — mounting the rich editor parses the stored
body but fires no change signal, and switching input methods never rewrites the value either —
and after an edit the serializer's canonical Markdown normalization is accepted. A fileless save
posts JSON, so it is byte-stable end to end; only a save with an image attached uses
`multipart/form-data`, whose browser encoding normalizes bare LF to CRLF (one byte per line break,
once; the renderer treats both identically).

The page has to show what the editor showed, so the editor writes Markdown for the server's reader and
not for its own. Where the vendor's serializers do otherwise, `withServerBlocks()` in
[`editor-extensions.ts`](../../resources/js/components/compose/editor-extensions.ts) replaces them: a
typed line that starts like a list, a heading or a rule is escaped, spaces at its start are dropped, a
line break in a table cell becomes a space, and a list right after another of its kind takes the other
marker (`*`, `1)`), as the two would read as one. The table
[`block-saves.json`](../../resources/js/components/compose/block-saves.json) is pinned on both sides, and
`round-trip.test.ts` saves documents of random text twice, which has to keep the text and then the bytes.

## Operator text

`MarkdownText::renderOperator()` is the same two-belt pipeline for Markdown an administrator writes.
It differs from a member body in two ways, both of which OpenPNE 3 operator HTML relied on:

- An image is drawn (`img` with `src`, `alt`, `title`), from an `http(s)` URL or a path on this site.
  A `data:` URL is not, although CommonMark alone would let a raster one through.
- A link may be relative or a `mailto:`. A URL with no scheme and no host resolves against this
  site and opens in place, as does a `mailto:`; any other link follows "Where a link opens".

Raw HTML in the source is escaped exactly as in a member body, so operator text cannot carry a
`form`, an `id` or `name`, a `data-*` attribute, an inline style or an unclosed tag into the page.

[`OperatorHtmlMarkdown`](../../app/Support/OperatorHtmlMarkdown.php) rewrites operator HTML into that
Markdown. It reads the HTML with an HTML5 tree builder, so a stray `</br>` is the line break a
browser made of it, and folds a newline between text lines into a space, since the browser showed no
break there. The result names what a reader loses, by removed element and by dropped attribute. Two
losses go unreported: formatting tags closed out of order keep their text but may lose the formatting
or link on the part a browser would have re-opened (the tree builder does not implement the adoption
agency algorithm), and bare URLs in text become links.

## Caching the rendered HTML

`MarkdownText::render()` is a pure function of its text, the operator flag and the site's `app.url`,
but the detail page renders the body again on every view, and for a long body the CommonMark parse
and the sanitizer are the heaviest part of the request. So the HTML is cached: a body of at least
`CACHE_FROM_BYTES` is rendered once and the result is reused. A shorter body skips the cache and is
rendered inline as before, so the common case gains nothing to lose.

The cache key is a content hash (`xxh128`) of the text, together with the operator flag, `app.url`
and the active locale (the external-link "opens in a new tab" notice is translated, so the same body
renders differently per language), so the output a key maps to can never change: an edited body
hashes to a new key and the old entry is simply never read again, and it falls out on its own when
the one-day TTL passes
(`PruneExpiredCache` sweeps expired rows on hosts without cron). The key also carries
`CACHE_GENERATION` and `ReleaseMarker::sha()`, so a change to the renderer or a new release moves
every body to fresh keys and no HTML rendered by older code is ever served. An output larger than
`CACHE_MAX_OUTPUT_BYTES` is returned but not stored, so one entry cannot grow without bound, and the
TTL bounds the store's total size. The lookup is wrapped so that any cache fault falls back to
rendering inline.

A preview renders with `render(..., cache: false)`: a draft is one member's unsaved text and the
preview fires as they type, so it would only churn the cache. The store is Laravel's default cache
(the database store unless a site configures otherwise), which every shared host already has.

## Excerpts and mail text

`BodyRenderer::excerpt` produces the single-line feed excerpt and `BodyRenderer::plainText` the
full-length flatten for text/plain mail. Notifications that embed a formatted body (topic/event
posted) must use `plainText` — raw markdown source must not reach a mail body — as must the MCP diary
tools ([mcp.md](mcp.md#diaries)). A Markdown excerpt renders only the head of the body, so the parse
each excerpt in a feed costs is bounded whatever the body's length.
