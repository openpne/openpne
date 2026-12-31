# Link cards

A URL pasted into a body renders as a card (the linked page's title, description, image and site), so
a reader can tell what a link is without opening it. The metadata comes from the structured tags in
the fetched page: **Open Graph** first, then **Twitter Cards** as its fallback, then plain HTML, with
**oEmbed** filling in only what those left out (`MetadataExtractor`, which never fetches;
`OembedClient`).

Every fetch here goes through the outbound seam ([outbound-http.md](outbound-http.md)), whose rules are in `SafeHttpFetcher`.

## The card is never HTML

Everything a card is drawn from is text plus a locally stored image, rendered as structured data next to
the body rather than inside it. `bodyHtml` is never assembled from anything a client supplied
([body-text.md](body-text.md#render-authority-is-the-server)) and the member-body sanitizer allowlist
has no `img` or `iframe` ([`MarkdownText`](../../app/Support/MarkdownText.php)); putting a card into the
body would break both.

## Which bodies carry one

Every body that carries text (`CardContext`) except direct messages: fetching a URL out of a private
message tells its destination that the link was shared, a different bargain from a body written into
a room. That talk carries cards and direct messages do not is deliberate rather than pending.

The card is the body's first URL, extracted per format by `BodyRenderer::urls` alongside rendering, so
what gets a card is what the reader sees linked: a Markdown code span yields none. A diary, a topic and an event may
have several ("Several cards in a long body").

An OpenPNE 3 body may hold a query's ampersands as `&amp;`. The card is for the address with them
decoded (`SyncLinkCard`), as the video in it is (`YoutubeVideo`): asked for as stored, `?a=1&amp;v=2`
names a field `amp;v`, and the site answers with some other page. The body's own link keeps the stored
text, as OpenPNE 3's did. A bare URL typed here with a literal `&amp;` is read the same way, the
column not saying where a plain body came from.

## Several cards in a long body

In a diary, a topic and an event (`CarriesLinkCards`), **each line that is only a URL has a card, drawn in that
line's place**. The author chooses by how the link is written: one within a sentence, on words, in a list or in a
quotation stays a link. A body where no line has a card keeps the one of its first URL, under the body, so that a post written before
this does not lose its card. Comments, timeline posts and talk are short and keep one.

- **Ten at most** (`SyncLinkCard::MOST_CARDS`), counted from the top. The rest stay links and nothing is asked of their sites. Drawing a hundred is no strain
  on the page. The limit is for its length, and for the fetches: a site that does not answer holds a worker for `job_timeout`, and
  where there is no worker the cards of everyone's posts are fetched one at a time.
  A card taken off whose line an edit pushed past the tenth is remembered, and can be put back once the line is within the ten.
- **An address has its card once**, at its first line.
- **The rows are in `body_link_cards`**, with whether the author took each off. `link_card_id` stays the first link's, wherever that
  stands. It is drawn under the body when no line has a card, so a line whose site is dead does not cost a post the card it had.
- **What stands where is worked out from the body at each view**, and a card is matched to its line by the address
  (`BodyAttachments::parts()`). So an edit need not detach these cards: the lines it keeps keep their cards at once,
  and a card whose line is gone is drawn nowhere until the job deletes its row. The picture's route asks the body for the same reason.

**The HTML is cut, never parsed and written again** ([`BodyParts`](../../app/LinkCard/BodyParts.php)). Each part is a piece of the
renderer's own output, so it is as safe as the whole, and the card stays outside it. The cuts are after a block at the top and at a line break directly in
a paragraph, which is closed there and opened again; a line inside any other element is never cut out.

The line is not drawn while its card is, since the card leads to the same address and names its host; it is back when the
card is off, has nothing to show, or was never fetched. **A video and a linked poll stand under their line**, which stays: they do not
lead where it does. A video linked twice plays at its first line, and its other lines have no card.

## When a card is fetched

Records from before link cards existed, or imported from OpenPNE 3, have never been examined, a
pending card held while the setting was off has never been fetched, and a card fetched a week ago has
expired; none is reachable from a write, so there are two triggers.

**On write**, the action that saved the body queues `SyncLinkCard` after the transaction commits. An
edit that touches the body or format also detaches the current card *in the same write*
(`clearLinkCardIfBodyChanged`, driven by Eloquent's dirty tracking so no call site restates which
fields the card depends on): until the job runs the page still renders, and the new text must not
appear under the previous body's card.

A body with this site's host in it is not queued: the same job runs in the request, right after the commit
(`SyncLinkCard::for`). A link to this site needs no fetch, and its author, whose page is drawn from the answer to
the write, would otherwise see the card or the poll only after a reload. Where that fails, the job is queued after all.

**On read**, [`LinkCardSync`](../../app/LinkCard/LinkCardSync.php) starts the work from the controller
of a detail page (talk's conversation page included), never from a feed, where one view would queue a
page's worth of jobs. Nothing runs inline; a page view never waits on the network.

`SyncLinkCard` is keyed by the record (it reads the body, attaches the card, queues a fetch if
needed) and `FetchLinkCard` by the URL (the job that touches the network). That split is what makes a
link a thousand people posted cost one request.

### The conversation page is talk's detail page

Talk has no detail page, so without a read trigger on the conversation page
([`LinkCardSync::ensureAll`](../../app/LinkCard/LinkCardSync.php)) a site that switches cards on would
gain nothing for what has already been said, and a fetch that failed once would never be asked again.
The same holds for a detail page's comment list. Relax any one of the three bounds on `ensureAll` and
the trigger becomes a crawl, above all on talk history imported from OpenPNE 3, which arrives entirely
unexamined.

**A card that lands after a page was rendered reaches the readers already holding that row** on the
Modern conversation page. The poll reads forward from a `(created_at, id)` position and attaching a card
moves neither half, so [`TalkCardDelivery`](../../app/Features/GroupTalk/TalkCardDelivery.php) gives the
message a new number of the version a reaction moves
([group-talk.md](group-talk.md#the-version-is-the-second-watermark)), and the next poll re-sends the row
with its card. `SyncLinkCard` does so for a card that can be drawn when it is attached, `FetchLinkCard` when a
card first fills in. Each writes first and looks for the other after, so a message attached while its
card was being fetched is reported by one of them. A filled card reports only the newest
`MAX_MESSAGES` messages holding its URL, because each takes its group's lock; older ones, a refresh of a
card already drawn, and the Classic page, whose poll takes no changed rows, wait for a reload.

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
   last would overwrite B's newer result; the fence makes A's write match nothing.

The claim carries the *state* it is claiming, not only the timing: `ShouldBeUnique` has a window, so
a duplicate delayed past it arrives after the first job succeeded and would otherwise fetch the same
URL again.

Due-ness is `LinkCard::isDueForFetch` rather than `isStale()`, which alone reads a *failed* card as
stale forever, so a dead URL would be queued straight through the backoff. A failed card is governed
by `next_attempt_at`, with a doubling backoff that is clamped.

**A card that already renders is never demoted by a failed refresh.** A refresh failing says nothing
about whether the metadata held is still good, and blanking it turns one bad request into a visibly
broken post. Only the schedule moves. Demoting the card while leaving `image_file_id` in place would
also keep the old image referenced by a card nobody renders, where no sweep could collect it.

## Links to this site are never fetched

A URL on this site's own host is **a pointer row, and content read from the record it names at render
time**; nothing about the destination is stored (`InternalCardRow`).

**Being ours is decided before being resolvable** ([`InternalUrl`](../../app/LinkCard/InternalUrl.php)).
A URL of ours that resolves to nothing (an OpenPNE 3 spelling, a list page, a route added since) is
still ours, because treating it as external would have this app request its own pages, which behind a
private address `PublicIpGuard` refuses, leaving a permanent supply of failed rows.

Host and port decide it, never the scheme: `http://` and `https://` of this site are the same server.
`LinkUrl` refuses a port other than 80 and 443 on both sides, so a site served on another port draws
no internal cards.

A link to a poll is drawn as the poll itself in the card's place ([polls.md](polls.md#its-link-draws-it)).

### Who may see one

**Two gates, and neither is a copy.** The owning unit has to be on, so switching diaries off takes
their previews with them. Then the record's own access rule decides, by delegation: a second
implementation of "who may read this topic" would drift silently.

For a reply the card is the thread's to authorize and the picture is the reply's own file, so a reader
the replier has blocked is offered a picture that 404s, the asymmetry the thread page already has.

### The URL is read again at render time

The pointer is not trusted on its own: the URL is resolved afresh and must still be ours and still
name the record the pointer does. A card is drawn beside its own `url`, which is what the reader
clicks; once this site has been renamed that address is somebody else's, and describing it with a
record of ours would describe one page while linking to another.

### The setting does not govern it

`LinkCardEnabled` is about *fetching*, and these cards need none, so they are drawn whatever it says,
and a body is examined whatever it says (`LinkCardSync`, `SyncLinkCard`). So `link_card_synced_at`
stays written once in a body's life. Nothing looks past the first URL for one of ours, since that
would make a body's card depend on when the job happened to run.

### Rows written before this existed

`FetchLinkCard` resolves the URL **before the claim** and converts a row of ours instead of requesting
it, which is the repair as well as the guard: rows minted earlier hold a card of the login screen or a
failure, and nothing else revisits them. The sync side converts one too, even when the address
resolves to nothing, since the row is shared by every body that mentions the URL and would otherwise
go on drawing a login screen under all of them.

### What a page of them costs

A card read one record at a time is three queries per row on the conversation poll, the app's most
frequent request. So every page eager-loads its cards before anything is serialized, and the records
the cards point at are read a kind at a time
([`InternalCardResolver`](../../app/LinkCard/InternalCardResolver.php)). A list added later gets that without opting in, since an opt-in would be missing from whichever list
nobody remembered. `InternalLinkCardQueryCostTest` holds surfaces to a count that does not move with
the number of rows.

What each rule asks about the *reader* (does this author block me, are we friends, what am I to this
group) is batched the same way, for the records just read, into a memo of pairs
([`ViewerRelations`](../../app/Support/ViewerRelations.php)). A write to a block, a friendship or a membership that forgets
`ViewerRelations::flush()` fails **open** and shows nothing at the call site, so
`ViewerRelationsFlushTest` checks the wiring.

### What does not reach back

**A body is examined once, until a migration clears its marker.** A kind added to the resolver later
does not reach bodies already marked, and links posted while a site was on a non-standard port were
never stored. That is the price of the marker that keeps a body with no link from being re-parsed on
every view. A change to how a body's URLs are read ships with a migration that clears `link_card_synced_at` only
when an old card may point somewhere the member did not write; a card merely missing or left over
waits for the body's next edit. A web process or queue worker still running the older version would mark a body again under the
older reading; the update procedure runs migrations while the site is down, when neither reads a
body ([`updating.md`](../updating.md)).

## What normalisation may and may not do

Two spellings of one page should share a card; two different pages must never collide (`LinkUrl`).

- **Normalised**: what does not change which resource is addressed, the fragment included, which never
  reaches the server.
- **Kept in full: the query, including an empty one.** Plenty of sites put the article id there, so
  stripping or reordering it would merge unrelated pages; and a server can tell `/a` from `/a?`.
  Tracking parameters therefore split the cache, the safe direction to be wrong in.
- `http` and `https` stay distinct: different origins.

## Encoding is not an edge case

Shift_JIS, EUC-JP and ISO-2022-JP pages are still numerous, and the parser assumes UTF-8. Getting this
wrong does not fail loudly; it stores a title of mojibake. The order in
[`Encoding`](../../app/LinkCard/Encoding.php) is the design, and each step is there because the obvious
alternative is wrong in a specific way:

1. **ISO-2022-JP first, when declared and carrying a designation sequence**, since it *passes* a
   UTF-8 validity check; returning early there leaves a title of raw `ESC $ B`.
2. **Then strict UTF-8.** Asking whether the *declared* charset fits does not work: almost any UTF-8
   Japanese text is also a valid CP932 sequence, so a page mislabelled Shift_JIS by a CMS template
   would be converted into mojibake. Shift_JIS lead bytes are invalid in UTF-8, so a genuine legacy
   page fails here and falls through.
3. **Then the declaration, then detection.**
4. **Then the declaration again, with substitution**, for a body cut mid-character by the read cap.

## The image is copied, and the order of checks is the safety

Card images are downloaded and stored as local `File` rows (`LinkCardImage`) rather than hot-linked,
so a reader's browser never contacts the linked site for them (a YouTube frame's own picture is the
exception, "YouTube videos"), the card survives the far end moving or blocking
referrers, and the existing thumbnail pipeline serves it.

**They carry no explicit visibility**, so the generic file route refuses them and they are served
through the route below, which asks the referencing body. The source URL is no evidence that they are
public: normalisation keeps the query, so the image behind a signed or expiring link is copied too,
and a public copy would outlive that expiry.

```
byte cap → finfo (real media type) → header dimensions → side and pixel limits
         → store (whose canonical re-encode is the decode)
```

Everything before the decode exists because a decoder allocates the whole picture before anything can
inspect the result, and an out-of-memory kill is not catchable ([security](security.md), "Decoding an
upload"). The card's own limit, in plain pixels, is checked first and the store's `ImageSourceLimit`,
counted GD's way, after it, so a card limit raised past the store's lets through pictures the store
refuses, and such a card has no picture.

The frame count is no part of that bound: GD decodes one frame and the `imgproxy` sidecar decodes out
of process under its own budgets ([images](images.md), "Processing"). What the card shows is a still
either way, since the `linkCard.image` route accepts neither the bare `w_h` canonical, the one form
that may keep frames, nor an `_a` form.

Bytes the sidecar cannot load answer as a processor outage (`FetchLinkCard`), so unlike under GD,
where the decode refuses them once, a broken `og:image` never settles: the card is refetched at the
backoff's ceiling.

SVG is refused: it is a scriptable document, and this one would be served from our own origin. The
bytes go through `FileUploader` as an upload, so a card image is served like any other picture,
from its canonical ([security](security.md), "Inline delivery is re-encoded").

## Serving the picture: the URL names the post

The address names a post through a [`CardContext`](../../app/LinkCard/CardContext.php) slug
(`/linkCard/{context}/{record}/…`, [`LinkCardImageController`](../../app/Http/Controllers/LinkCardImageController.php)).
A signed URL would replace none of the controller's checks: signing proves the link was issued, not
that what it described is still true.

**A card image is authorized exactly as the page that shows it.** A reply is asked about through its
thread's root, as the page re-centers a reply permalink to the root (`ShowTimelinePost`); a comment is
asked about by the body it hangs under. That is exactly the page's audience because
`TimelinePost::replies()` and the comment lists carry no per-row filter, and because every feed reads
top-level rows only, so the thread page is where a reply is drawn. Put a filter in `replies()`, or a
reply into a feed, and one side gives.

## Drawing it

[`LinkCardSerializer`](../../app/LinkCard/LinkCardSerializer.php) is the one shape both surfaces read.
The metadata and the picture are gated together: a rule applied only where the image URL is built
would leave a title in a payload whose picture was unreachable.

**The domain is always shown, and shown first**, by both renderers; why it is the host is on
`LinkCardSerializer`.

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

### Taking a card off

The author of a body, and nobody else, can take its card off and put it back
([`LinkCardVisibilityController`](../../app/Http/Controllers/LinkCardVisibilityController.php)): an × in
Modern, a small form that needs no script in Classic. `BodyAttachments::for()` hands the button out as
`linkCardControl`, null for every other reader.

Of several cards each has its own button, and the choice is `body_link_cards.is_hidden`. Such a row stays while the link is
anywhere in the body, so the choice outlives an edit that moves the link into a sentence and one that moves it back
(`SyncLinkCard::attachLong()`).

The body's own row keeps the first link's card, when that was taken off, in `hidden_link_card_id`, and the card is hidden while `link_card_id` is
that same one (`HasLinkCard::hidesLinkCard()`). So the choice is about a link rather than about the post: **an
edit that keeps the first link keeps the card off**, although every edit clears `link_card_id` and the job
attaches it again, and a different first link brings its own card.

The press names the link it is about. One from a page drawn before the link changed is refused, and one made before the
job has read an edited body has the body read there and then, since the page still draws the card.

A hidden card has no title, no description and no picture in any payload, its picture's address answers 404, and
neither reading nor editing the post fetches it again. A video's frame and a linked poll have no such button: they are drawn
in place of the card.

## YouTube videos

A YouTube URL in a body also gets a player, opened in place when the reader, signed in or not, presses
its frame. Before that press the reader's browser requests only the frame's picture from YouTube.

**The picture is YouTube's, loaded by the reader's browser with the page.** Its address is built from the
checked ID like the player's, the frame makes the server fetch nothing, and `referrerpolicy="no-referrer"`
keeps the page's address from YouTube, which still receives the reader's IP address. A link card for the same
URL is fetched as any other under `LinkCardEnabled`, page and image included, but inside the frame it
lends only its title: the stored copy is re-encoded, where YouTube's Developer Policies Guide asks for
its thumbnails shown unaltered. The file is `hqdefault.jpg`, since larger sizes are missing for some
videos; it is 4:3 with black bars around a 16:9 picture, and the frame covers its box with it,
which crops those bars and, for a 4:3 or vertical video, the picture's edges.

**The player is assembled from the video's ID, never from the URL or from oEmbed `html`.** `YoutubeVideo`
reads an 11-character ID and a start second out of the URL, and the iframe's `src` is a constant host
plus those two, so the parser's mistakes can name another video but cannot put anything else into the
page. Both renderers check the ID against the same pattern again before building the iframe.

**Videos come from the body, not from the card row.** A card is not for every URL and is not synced
from a feed, so a body that links three videos, or an imported row nobody has opened, would otherwise
get none. Direct messages get them too: the server sends YouTube nothing, so what reaches
YouTube is the reader's own requests for the picture and, on a press, the player.

**Whether a card is drawn as a card or inside its video's frame is decided once**, in
`BodyAttachments`, by comparing IDs; the two surfaces never decide it separately, as with `CardLayout`.

The iframe's attributes are the smallest set measured to play: `youtube-nocookie.com` (it set no
cookies through a playback, where `www.youtube.com` set five); `referrerpolicy="strict-origin-when-cross-origin"`
(the player refuses to start with no referrer); `sandbox` with scripts, same-origin and popups (the
player stays blank without same-origin, and YouTube's policies forbid disabling the links inside it), but
not top navigation. The frame is the player's own box, sized and placed as the player will be, so the
press starts the video where the reader pressed: only the player that press builds carries `autoplay=1`
and `autoplay` in `allow`, and one rebuilt under an open frame waits for its own button. How much of
the frame shows is not measured: the reader's press is the start. Whether the press counts is the
browser's autoplay policy: Playwright's WebKit 26.5 opened the player on the press and started it only
on a second press, on the player's own button. The player is never smaller than 200 px wide, YouTube's
minimum: a narrower frame is a link.

## The setting

`SnsSettingKey::LinkCardEnabled`, **off unless an operator turns it on**: whether the server requests
the URLs in its bodies, friends-only and private ones included, is a decision about what this
deployment tells the wider web, not a display preference. OpenPNE 3's
`enable_cmd` is not an ancestor: it embedded three named services in the reader's browser, where this
fetches arbitrary hosts from the server. Its YouTube part is `SnsSettingKey::YoutubeEmbedEnabled`,
which is on by default because the server requests nothing for it; what a reader's browser then
asks YouTube for is said on the setting's screen.

It is read through `App\LinkCard\LinkCardSettings` by the read path (refetch no due card), the sync job
(queue no fetch), the fetch job (make no request, even one queued while it was on), the serializer
(show no card fetched earlier) and the image route; they all have to agree or the switch does not mean
what it says. Examining a body is not its business ("The setting does not govern it"), so a site that
never turns it on still holds a pending row per distinct external URL its bodies lead with.

## Cleaning up

`openpne:prune-link-cards` deletes cards no body points at, with every picture stored for them,
because while a card exists nothing else collects those bytes. Only cards untouched for the grace
period (`--days`) are candidates, so a card created a moment ago, whose owning record has not been
written yet, is never one.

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

`link_card_id` is indexed on SQLite by its own migration, or the sweep is a full scan of every body
table per candidate.

The sweep runs weekly ([`routes/console.php`](../../routes/console.php)): an unreferenced card is cache
rather than harm, and the sweep walks every card. Each card is deleted in a statement of its own, so a
run is as long as the orphans it finds, and the first run on a site that has never swept carries every
one since link cards arrived; `--dry-run` says how many first.
