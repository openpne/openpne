# Link cards

A URL pasted into a body renders as a card (the linked page's title, description, image and site), so
a reader can tell what a link is without opening it. The metadata comes from the structured tags in
the fetched page: **Open Graph** first, then **Twitter Cards** as its fallback, then plain HTML, with
**oEmbed** filling in only what those left out (`MetadataExtractor`, which never fetches;
`OembedClient`). Open Graph is read before oEmbed is called because it costs nothing beyond the
response already in hand, so the common case is one request per link instead of two.

Every fetch here goes through the outbound seam ([outbound-http.md](outbound-http.md)), whose rules are in `SafeHttpFetcher`.

## The card is never HTML

Everything a card is drawn from is text plus a locally stored image, rendered as structured data next to
the body rather than inside it. `bodyHtml` is never assembled from anything a client supplied
([body-text.md](body-text.md#render-authority-is-the-server)) and the member-body sanitizer allowlist
has no `img` or `iframe` ([`MarkdownText`](../../app/Support/MarkdownText.php)); putting a card into the
body would break both.

So **oEmbed's `html` field is never read**: it is provider-authored markup, usually an iframe, and
text and an image already give everything it could. `OembedClientTest` pins that no field of the
extracted metadata carries markup.

## Which bodies carry one

Every body that carries text (`CardContext`) except direct messages: fetching a URL out of a private
message tells its destination that the link was shared, a different bargain from a body written into
a room. That talk carries cards and direct messages do not is deliberate rather than pending.

The card is the body's first URL, extracted per format by `BodyRenderer::urls` alongside rendering, so
what gets a card is what the reader sees linked: a Markdown code span yields none.

## When a card is fetched

Records from before link cards existed, or imported from OpenPNE 3, have never been examined, a
pending card held while the setting was off has never been fetched, and a card fetched a week ago has
expired; none is reachable from a write, so there are two triggers.

**On write**, the action that saved the body queues `SyncLinkCard` after the transaction commits,
because the job re-reads the record by id and would otherwise find it missing or find the text before
the edit. An edit that touches the body or format also detaches the current card *in the same write*
(`clearLinkCardIfBodyChanged`, driven by Eloquent's dirty tracking so no call site restates which
fields the card depends on): until the job runs the page still renders, and the new text must not
appear under the previous body's card. The job's final write is conditional on the body still being
the one it parsed, since an unconditional write after an edit in between would attach the old body's
card to the new text and mark it examined. It writes through the query builder rather than saving the
model, because even `saveQuietly` bumps `updated_at`.

**On read**, [`LinkCardSync`](../../app/LinkCard/LinkCardSync.php) is called from the controller of a
page that renders the body (a detail page, with the comments or replies it renders, and talk's
conversation page), after authorization, never from a serializer and never from a feed, where one view
would queue a page's worth of jobs. Nothing runs inline; a page view never waits on the network.

`SyncLinkCard` is keyed by the record (it reads the body, attaches the card, queues a fetch if
needed) and `FetchLinkCard` by the URL (the job that touches the network). That split is what makes a
link a thousand people posted cost one request.

`link_card_synced_at` distinguishes "examined, has no link" from "never examined". Without it the read
path could not tell whether there is work to do, and a body with no URL would be re-parsed on every
view forever.

### The conversation page is talk's detail page

Talk has no detail page, so without a read trigger on the conversation page
([`LinkCardSync::ensureAll`](../../app/LinkCard/LinkCardSync.php)) a site that switches cards on would
gain nothing for what has already been said, and a fetch that failed once would never be asked again.
The same holds for a detail page's comment list. Three bounds together keep a list trigger from being
a crawl:

- a record is examined **once in its life**, so re-opening a room queues nothing;
- a due card is decided by `isDueForFetch`, so a URL serving out its backoff is not re-queued per view
  (a URL of ours still carrying a fetch is offered past it, and converges in one conversion);
- a URL is one card, so what a room costs is its number of *distinct* links.

Relax any one of them and the trigger becomes a crawl, above all on talk history imported from
OpenPNE 3, which arrives entirely unexamined. Rows read only to decorate the page (a
reply's parent) are excluded: they arrive without their card loaded.

**A card that lands after a page was rendered does not reach a reader who already holds that row.**
The poll reads forward from a `(created_at, id)` position and attaching a card moves neither half, so
the message shows without its card until a reload. A reaction on the message happens to deliver it,
since a touched row is re-serialized in full with its card; closing the gap means giving talk's
reaction watermark ([group-talk.md](group-talk.md#the-version-is-the-second-watermark)) the wider
meaning of "this row changed".

Reads through the MCP tools trigger none of this: a bot polling a room would otherwise drive this
site's outbound requests, and what it reads is the body text, where the URL already is.

### Two workers, one URL

A popular link arrives as many identical jobs, and a slow job can come back after a newer one has
already answered. Three mechanisms, each covering what the previous one does not:

1. **`ShouldBeUnique`** collapses the duplicates a burst produces, before they queue.
2. **A conditional UPDATE claims the fetch** (`LinkCard::claimFetch`): of the jobs that do run, one
   proceeds.
3. **Every write back is fenced on the lease the claim returned** (`LinkCard::completeFetch`). Worker A
   takes the lease and stalls, the lease expires, worker B claims and finishes, and A returning at
   last would overwrite B's newer result; the fence makes A's write match nothing. An image A had
   already stored is deleted then, since nothing references it.

The claim carries the *state* it is claiming, not only the timing: `ShouldBeUnique` has a window, so
a duplicate delayed past it arrives after the first job succeeded and would otherwise fetch the same
URL again.

Whether a card is due is one predicate, `LinkCard::isDueForFetch`, used by the queueing side, the read
path and the claim alike. `isStale()` alone reads a *failed* card as stale forever, since failures
carry no expiry, so a dead URL would be queued straight through the backoff. A failed card is governed
by `next_attempt_at`, with a doubling backoff that is clamped.

**A card that already renders is never demoted by a failed refresh.** A refresh failing says nothing
about whether the metadata held is still good, and blanking it turns one bad request into a visibly
broken post. Only the schedule moves. Demoting the card while leaving `image_file_id` in place would
also keep the old image referenced by a card nobody renders, where no sweep could collect it.

## Links to this site are never fetched

A URL on this site's own host is **a pointer row, and content read from the record it names at render
time**; nothing about the destination is stored. One row is shared by every body that mentions a URL,
and what a card of a members-only diary says depends on who is reading it, so there is nowhere on the
row to put it. The pointer is `internal_context` (an
[`InternalCardTarget`](../../app/LinkCard/InternalCardTarget.php) slug) and `internal_record_id`, with
`status` = `internal` and every metadata column null (`InternalCardRow`).

**Being ours is decided before being resolvable.** [`InternalUrl`](../../app/LinkCard/InternalUrl.php)
answers two questions: is this host ours, and does the path name a record. A URL of ours that resolves
to nothing (an OpenPNE 3 spelling, a list page, a route added since) is still ours and never handed to
the fetcher. Treating it as external would have this app request its own pages, which behind a
private address `PublicIpGuard` refuses, leaving a permanent supply of failed rows.

Host and port decide it, never the scheme: `http://` and `https://` of this site are the same server.
`LinkUrl` refuses a port other than 80 and 443 on both sides, so a site served on another port draws
no internal cards.

### Who may see one

**Two gates, and neither is a copy.** The owning unit has to be on, checked before the record is
loaded, so switching diaries off takes their previews with them. Then the record's own access rule
decides, by delegation: a second implementation of "who may read this topic" would drift silently. A
record that is gone, one the reader may not see, and a row whose pointer names a kind this app no
longer has all answer the same way, no card, so the card is not an oracle over records the reader
cannot open.

A member's profile takes both halves of its page's gate: the block policy lets a guest through (a
guest is nobody to block), so what answers a signed-out reader is the profile's own web-public
setting. [`ProfileAccess`](../../app/Features/Profile/ProfileAccess.php) holds that pair.

The picture is the record's own file at its own address, so `FilePolicy` authorizes the bytes against
the same record whose rule admitted the card; the `/linkCard/…` route refuses internal rows. For a
reply the card is the thread's to authorize and the picture is the reply's own file, so a reader the
replier has blocked is offered a picture that 404s, the asymmetry the thread page already has.

### The URL is read again at render time

The pointer is not trusted on its own: the URL is resolved afresh and must still be ours and still
name the record the pointer does. A card is drawn beside its own `url`, which is what the reader
clicks; once this site has been renamed that address is somebody else's, and describing it with a
record of ours would describe one page while linking to another.

### The setting does not govern it

`LinkCardEnabled` is about *fetching*, and these cards need none, so they are drawn whatever it says.
That reaches the read trigger and `SyncLinkCard`: a page view queues an unexamined record whatever the
switch says, and the job examines the body either way. A body whose first URL is ours gets its card,
one with no URL is marked done, and one whose first URL is external is attached to its pending card
without a fetch, which the read trigger's due check fetches once the switch returns. So
`link_card_synced_at` stays written once in a body's life. Nothing looks past the first URL for one of
ours, since that would make a body's card depend on when the job happened to run.

### Rows written before this existed

`FetchLinkCard` resolves the URL **before the claim** and converts a row of ours instead of requesting
it, which is the repair as well as the guard: rows minted earlier hold a card of the login screen or a
failure, and nothing else revisits them. The read trigger offers such a row whatever the setting says
and whether or not it is due, and the job converts before it consults the setting. The sync side
converts one too, even when the address resolves to nothing, since the row is shared by every body
that mentions the URL and would otherwise go on drawing a login screen under all of them.

The conversion clears the metadata and deletes the pictures the fetch had stored. They are found by
what the files say they belong to and deleted *after* the row is converted, not from the column as it
read before: a fetch in flight can store its own picture in that window. Nulling `next_attempt_at`
releases the lease, so a fetch in flight fails its fence. Behind that sits the claim's own
`status != internal` condition, which covers a row already internal whose host has since been renamed.

### What a page of them costs

A card read one record at a time is three queries per row on the conversation poll, the app's most
frequent request. So every page eager-loads its cards before anything is serialized, each row
announces its pointer as it is hydrated, and the first card that needs a record reads every record the
page will ask for together ([`InternalCardResolver`](../../app/LinkCard/InternalCardResolver.php)). A
list added later gets that without opting in, since an opt-in would be missing from whichever list
nobody remembered. `InternalLinkCardQueryCostTest` holds surfaces to a count that does not move with
the number of rows.

What each rule asks about the *reader* (does this author block me, are we friends, what am I to this
group) is batched the same way: the moment a kind's records are read, the relations those rules will
ask for are read for that set, one query each, into a memo of **pairs**
([`ViewerRelations`](../../app/Support/ViewerRelations.php)). Nothing is loaded on the strength of who
is reading, so the memo is bounded by the page rather than by the reader's social graph. Every rule
keeps one path (the memo if the pair is in it, its own query if not), and a pair found *unrelated* is
memoized too, or a page of strangers would pay per row. `ViewerRelationsTest` pins the bulk and
single-row reads against each other branch by branch.

The memo is answers taken at a moment, so a write to a block, a friendship or a membership drops it
(`ViewerRelations::flush()`). Forgetting that call fails **open** and shows nothing at the call site,
so `ViewerRelationsFlushTest` checks the wiring.

### What does not reach back

**A body examined once is never examined again.** A kind added to the resolver later does not reach
bodies already marked, and links posted while a site was on a non-standard port were never stored.
That is the price of the marker that keeps a body with no link from being re-parsed on every view.

## What normalisation may and may not do

Two spellings of one page should share a card; two different pages must never collide (`LinkUrl`).

- **Normalised**, because none of it changes which resource is addressed: scheme and host case,
  default port, trailing dot, IDN to Punycode, and the fragment, which never reaches the server.
- **Kept in full: the query, including an empty one.** Plenty of sites put the article id there, so
  stripping or reordering it would merge unrelated pages; and a server can tell `/a` from `/a?`.
  Tracking parameters therefore split the cache, the safe direction to be wrong in.
- `http` and `https` stay distinct: different origins.
- Ports are restricted to those `SafeHttpFetcher` dials; accepting more would only mint cards for URLs
  the fetcher then refuses.

## Encoding is not an edge case

Shift_JIS, EUC-JP and ISO-2022-JP pages are still numerous, and the parser assumes UTF-8. Getting this
wrong does not fail loudly; it stores a title of mojibake. The order in
[`Encoding`](../../app/LinkCard/Encoding.php) is the design, and each step is there because the obvious
alternative is wrong in a specific way:

1. **ISO-2022-JP first, when declared.** It encodes Japanese within the ASCII byte range using escape
   sequences, so it *passes* a UTF-8 validity check; returning early there leaves a title of raw
   `ESC $ B`. The condition is that it was declared ISO-2022-JP and contains a designation sequence,
   not that it is valid: a body cut mid-sequence is invalid yet still ISO-2022-JP. A declaration with
   no escapes anywhere is a mislabel, treated as the UTF-8 it validates as.
2. **Then strict UTF-8.** Asking whether the *declared* charset fits does not work: almost any UTF-8
   Japanese text is also a valid CP932 sequence, so a page mislabelled Shift_JIS by a CMS template
   would be converted into mojibake. Shift_JIS lead bytes are invalid in UTF-8, so a genuine legacy
   page fails here and falls through.
3. **Then the declaration, then detection.**
4. **Then the declaration again, with substitution.** A body cut mid-character by the read cap is
   valid in nothing, and a blanket UTF-8-from-UTF-8 at that point replaces every multi-byte character
   in the whole prefix. Converting from the declared charset replaces only the incomplete tail.

Both declaration spellings are read: `<meta charset>` and the older
`<meta http-equiv="Content-Type" content="...; charset=...">`, which is what these pages carry.

## The image is copied, and the order of checks is the safety

Card images are downloaded and stored as local `File` rows (`LinkCardImage`) rather than hot-linked,
so a reader's browser never contacts the linked site, the card survives the far end moving or blocking
referrers, and the existing thumbnail pipeline serves it.

**They carry no explicit visibility**, so the generic file route refuses them. Marking them public
would serve them to anyone holding the token, and a card attaches to friends-only diaries as readily
as to open ones. The source URL is no evidence otherwise: normalisation keeps the query, so the image
behind a signed or expiring link is copied too, and a public copy would outlive that expiry and the
body's own visibility. They are served through the route below, which asks the referencing body.

```
byte cap → finfo (real media type) → header dimensions → side and pixel limits
         → store (whose canonical re-encode is the decode)
```

Everything before the decode exists because a decoder allocates the whole picture before anything can
inspect the result, and an out-of-memory kill is not catchable. So the size must be bounded from data
that is cheap to read, **total pixels as well as each side**: the per-side limit alone permits
5000 × 5000, which under GD costs some 200 MB ([security](security.md), "Decoding an upload"). The
card's own limit, in plain pixels, is checked first and the store's `ImageSourceLimit`, counted GD's
way, after it, so a card limit raised past the store's lets through pictures the store refuses, and
such a card has no picture. `LinkCardImageTest` asserts the processor is not called for an oversized
header or pixel count, and *is* called for an acceptable one.

The frame count is no part of that bound: GD decodes one frame and the `imgproxy` sidecar decodes out
of process under its own budgets ([images](images.md), "Processing"). What the card shows is a still
either way, since the `linkCard.image` route accepts neither the bare `w_h` canonical, the one form
that may keep frames, nor an `_a` form.

A processor outage during the import stores the card's text and leaves its picture columns untouched,
stale at once and scheduled under the usual backoff, so the picture is asked for again while the text
renders. Bytes the sidecar cannot load answer as an outage too, so unlike under GD, where the decode
refuses them once, a broken `og:image` never settles: the card is refetched at the backoff's ceiling.

Content-Type is the far end's claim, so the real type comes from `finfo`. SVG is refused: it is a
scriptable document, and this one would be served from our own origin. The bytes go through
`FileUploader` as an upload, so a card image is served like any other picture, from its canonical
([security](security.md), "Inline delivery is re-encoded").

## Serving the picture: the URL names the post

One card is shared by every body that mentions the URL, so a card image can sit under a world-readable
diary and a private one at the same moment. Nothing about the `File` can answer "may this person see
it"; only the post being looked at can. So the address names that post:

```
/linkCard/{context}/{record}/img/{format}/{geometry}/{name}.{ext}
```

`context` is a [`CardContext`](../../app/LinkCard/CardContext.php) slug, a closed enum rather than a
class name or morph type, because the URL may choose which post is consulted and never which model the
app resolves. `canView` delegates to each kind's own access rule. `CardContext::imageUrl` builds the
address, so a caller cannot reach for `File::url()` and get a link that authorizes the wrong thing.

[`LinkCardImageController`](../../app/Http/Controllers/LinkCardImageController.php) re-derives every
condition from current data on every request, because each is something a URL can outlive. A signed
URL replaces none of it: signing proves the link was issued, not that what it described is still true.
The module check is the rule [`FilePolicy`](../../app/Policies/FilePolicy.php) applies for the same
reason: bytes fetched by URL have no page to mediate them, so switching a unit off has to stop its
images too. Both directions of the file-to-card relation are checked; file-to-card is unreachable
through a well-formed database and exists for a row that is wrong, so a card whose `image_file_id`
names an avatar serves nothing rather than the avatar.

**A card image is authorized exactly as the page that shows it.** A reply inherits the root's
visibility (`CreateReply`) but carries its own author, and `TimelineAccess::canView` reads the row's
author, so the reply's own rule would admit the *replier's* friends, who cannot open the thread. The
page re-centers a reply permalink to the root (`ShowTimelinePost`), and `CardContext` asks the same
question of the same row; a comment is asked about by the body it hangs under. That is exactly the
page's audience because `TimelinePost::replies()` and the comment lists carry no per-row filter, and
because every feed reads top-level rows only, so the thread page is where a reply is drawn. Put a filter
in `replies()`, or a reply into a feed, and one side gives.

Responses are `private, no-store`: the answer depends on who asked, and a cached copy outliving a post
going private is the failure this route exists to prevent. `Cross-Origin-Resource-Policy: same-origin`
stops a cross-origin load from reporting, by succeeding or failing, whether the requester can see a
post they were never shown. Everything refuses as 404, since a 403 would confirm a card exists on a
post the asker cannot see.

## Drawing it

Every field is text a page we do not control chose to publish, so it reaches a template as a string to
be escaped, and the picture comes from this site.

[`LinkCardSerializer`](../../app/LinkCard/LinkCardSerializer.php) is the one shape both surfaces read,
so the gates (whether the setting is on, whether the card has enough to draw, which URL its picture is
served from) are decided once rather than drifting between Classic and Modern. A fetch can succeed
against a page with no metadata, so a card renders only when it succeeded **and** has a title
(`LinkCard::isRenderable`). The metadata and the picture are gated together: a rule applied only where
the image URL is built would leave a title in a payload whose picture was unreachable.

**The domain is always shown, and shown first.** A title is written by the page being previewed and
can claim to be anyone; the host from the URL is the one part of a card that cannot misstate where the
link goes. It is never `og:site_name`, the page naming itself being exactly what can lie.

The card is one link and opens where a body link would ([body-text.md](body-text.md), "Where a link
opens"). **The body keeps its URL**: it is the author's text, and for a viewer whose card failed or who
is on a build where the feature is off, the link has to still be there.

### Two shapes, chosen by the picture

A big landscape picture is a preview and is drawn **across the card, under the words**; a small or
square one is an icon and sits **beside them**. Neither shape survives the other's picture: a 64px logo
blown across the card, or a magazine cover shrunk into a 120px tile.

[`CardLayout::forImage()`](../../app/LinkCard/CardLayout.php) decides, and the value it returns is what
crosses to the renderers: two renderers each asking "is this big enough" would drift into one surface
enlarging what the other tiles. A fetched card asks it through `LinkCard::hasLargeImage()` and an
internal one from the record's own file, so the two kinds cannot take different shapes at the same
size either.

**The dimensions come from the `File`, not from `link_cards.image_width/height`.** Those columns are
what the container declared, recorded before decoding as part of the size guard and read by nothing;
`files` holds what the bytes render at, EXIF Orientation applied ([images.md](images.md)). For a
sideways-shot JPEG the two disagree by a quarter turn.

In the components (`link-card.tsx` and `image-grid.tsx` for Modern; Classic's
`link-card.blade.php` copies the banner ratio and the `boxedPictureMaxWidth` formula in CSS, and the
two must agree):

- **The wide picture is cut to the banner shape** (1.91:1, what pages publish), never enlarged past its
  own width. A card's picture is the linked page's furniture, not a member's framing of their own
  photo, so the reason the image grid never crops a lone hero does not carry over, and a fixed ratio
  keeps a column of cards from ragging.
- **It is held to the box a member's own picture gets in a comment or a chat row** (the image grid's
  `boxedPictureMaxWidth`), so the page's furniture never outsizes the member's own photo beside it.
- **A card is as wide as the words it belongs to**: it restates something in the body, so the body's
  column is its width. An attached photo keeps its own column, which in a conversation is narrower
  than the words, so a message carrying both draws the card's frame to the words' edge and the photo short of it; the
  asymmetry is the distinction between this app restating a page and the author framing a picture.
- **Modern's compact picture is fixed in width and stretched in height**, as tall as the words beside
  it (Classic's is a fixed square).
  That stays a shrink rather than a blurry enlargement because the text block (host, a two-line title,
  one line of description) cannot outgrow the stored 120px square.

## Testing against the real guard

`FakesOutboundTransport` substitutes the socket and the DNS resolver **underneath** a real
`SafeHttpFetcher`, never the fetcher itself. A stubbed fetcher would let these tests pass while the
destination check, the connection pin, the byte cap and the media-type rules never ran. The fake also
reports the pinned address as the peer by default: a fake reporting none would send every test down
the unverified path, the shape of the hole the suite exists to catch.

## The setting

`SnsSettingKey::LinkCardEnabled`, **off unless an operator turns it on**. It is the setting that makes
the site issue outbound requests, for URLs in friends-only and private bodies as well as open ones: a
decision about what this deployment tells the wider web, not a display preference. OpenPNE 3's
`enable_cmd` is not an ancestor: it embedded three named services in the reader's browser, where this
fetches arbitrary hosts from the server.

It is read through `App\LinkCard\LinkCardSettings` by the read path (refetch no due card), the sync job
(queue no fetch), the fetch job (make no request, even one queued while it was on), the serializer
(show no card fetched earlier) and the image route; they all have to agree or the switch does not mean
what it says. Examining a body is not its business ("The setting does not govern it"), so a site that
never turns it on still holds a pending row per distinct external URL its bodies lead with.

## Cleaning up

`openpne:prune-link-cards` deletes cards no body points at, with every picture stored for them (the
current one and any generation a refetch left, tied to the card only by relation), because while a
card exists nothing else collects those bytes. Only cards untouched for the grace period (`--days`)
are candidates, so a card created a moment ago, whose owning record has not been written yet, is never
one. A refetch that completes deletes the picture it
replaced, found by the same relation and never by the id alone. The sweep's second step takes the
pictures whose card is gone, under the same grace period, so a picture a fetch in flight just stored is
left to that fetch's own fence.

It is a sweep rather than something the posting path does inline, because cards are shared by URL: no
single record dropping its reference proves the card unused, and checking inline would put a
count-then-delete race on the posting path.

The sweep has a race the grace period does not cover. A new post of a URL nobody has used for weeks
picks up the *existing* row, and `cardFor` does not touch `updated_at`, so a card can be adopted
between being selected and being deleted. **The delete therefore repeats its conditions** and lets the
database order the two writes: if the attach commits first the `NOT EXISTS` sees it; if the delete
commits first the attach fails on the foreign key, so its marker is never written and the next view
retries. That matters because the attach writes `link_card_id` and `link_card_synced_at` together: a
delete landing between them would leave the body marked examined with no card, which the read path
reads as "no link" and never revisits.

The body tables come from `CardContext::table()`, so a body kind added later cannot be left out. The
**tables** and nothing else: the query `find()` builds serves one record to one viewer, and a filter of
that kind crossing into the sweep would read a row still holding a card as no reference, deleting a
card in use.

`link_card_id` is indexed on SQLite by its own migration: InnoDB creates a backing index for every
foreign key and SQLite creates none, so without it the sweep is a full scan of every body table per
candidate.

The sweep runs weekly ([`routes/console.php`](../../routes/console.php)): an unreferenced card is cache
rather than harm, and the sweep walks every card. Each card is deleted in a statement of its own, so a
run is as long as the orphans it finds, and the first run on a site that has never swept carries every
one since link cards arrived; `--dry-run` says how many first.
