# Images

An uploaded picture is stored once and drawn from generated variants, served at OpenPNE 3's
`/cache/img/{format}/{geometry}/{name}.{ext}` address. Generation and caching are
[`ImageCache`](../../app/Files/ImageCache.php); the geometry grammar and the size whitelist are
[`ImageTransform`](../../app/Files/ImageTransform.php) and `config/openpne.php`. This document
covers the part a caller decides: **which variant to ask for**, and the intrinsic size that travels
beside it.

## A variant is a source, not a box

Where CSS decides the size (every Modern surface), a variant is a candidate in a `srcset` and the
browser picks from it. Attachment serializers therefore ship **ladders**, not a pair keyed to one
placement: the same record is drawn in a 300px post cell and a 192px boxed cell, and a candidate
list that names densities for one of those is wrong for the other. Naming a 1200px source "2x"
only holds if the box is 600 CSS px wide.

So the descriptors are `w` — each candidate states its real intrinsic width, and the browser
combines that with the `sizes` the placement declares. Density follows from the two, per placement,
instead of being asserted by the server.

## The two ladders

[`ImageLadder`](../../app/Files/ImageLadder.php) builds every Modern picture payload: `fitSources`
(a square box, aspect ratio kept, never upscaled), `cropSources` (filling the cell ratio exactly,
upscaling a smaller source) and `animatedSources` ([below](#which-placements-animate)).

`cropSources` is keyed by the cell ratio `image-grid.tsx` paints — `tall` 3:4, `wide` 3:2. The crop
happens **once, on the server, at the ratio the cell actually is**. Cropping to a square and letting
CSS `object-fit: cover` finish the job is not the same picture: cover scales until the shorter side
fills, so a square source in a 3:2 cell is zoomed 1.33x past what a 3:2 crop would show and loses
the top and bottom of the frame. CSS `cover` is still applied on the cell, but with the source
already at the cell's ratio it only scales — it does not re-crop.

A crop candidate's intrinsic width is exactly the number in the URL, so its `w` descriptor is
literal. A fit candidate's is not: `w640_h640` of a portrait is narrower than 640, and of a source
smaller than the box it is the source's own width. The client derives it from `width`/`height`,
which travel in the same entry. **With no recorded size there is nothing to derive**, so a surface
then drops the `srcset` and paints the middle fit candidate alone.

The ladders are shared across every placement, which is what makes them safe to serve without
knowing the placement — and what leaves a floor: the smallest candidate is larger than the smallest
box any surface paints, so a 192px boxed cell at 1x still fetches a 300px-class crop. That is a
bounded overshoot of tens of kilobytes, taken deliberately: closing it means per-placement
candidates, and every added size multiplies cached variants across the whole file corpus.

The avatar squares have a ceiling of the same kind: a member page's 120px face takes the 320px crop, the
avatar editor's 128px preview too, and a 48px face in a list the 120px one, so on a screen of three pixels
to a CSS pixel each is enlarged by a tenth to a quarter. At the size of a face that is hard to see, and the
sizes that would close it (384 and 144) would be drawn for every avatar on the site, so they are not offered.

## A variant may be asked for as WebP

The URL names the format it wants twice, as OpenPNE 3's did (`/cache/img/webp/w640_h640/{name}.webp`),
and that format is either the file's own or WebP. `ImageLadder` asks for WebP for its three ladders,
and [`CoverRungs`](../../app/Files/CoverRungs.php) for the header image's two rungs,
wherever the processor writes it ([`ImageIntake::writesWebp`](../../app/Files/ImageIntake.php):
always under `imgproxy`, under `gd` when the host's libgd was built with it); every other variant
URL — the 120px square, the canonical (`w_h`, re-encoded but never transcoded), the link-card
ladders, the avatar squares, everything Classic paints — is in the file's own format. A host whose
GD cannot write WebP answers a WebP transcode URL with a 404 rather than a refusal it would remember.

For a photograph or a screenshot the WebP rung is lighter by a quarter to most of its size; for a
one-pixel regular pattern — a screentone, a QR code, dense one-bit text — it is several times
heavier, and the ladder makes no per-picture choice. At the default quality the rung is lossy
whatever the source, so a PNG's Modern rungs are not lossless while its 120px square and canonical
stay PNG. The ladder carries no own-format fallback: WebP is shown by every current browser (Safari
and iOS from version 14), a floor no higher than the one the front end already assumes (Vite's
default build target, Safari 16.4); Classic keeps every picture in its own format.

## Drawn when posted

A variant is otherwise drawn by the first request for it, inside that request
([Drawing once](#drawing-once)). A picture attached to a post — the related types
[`PostImages::LADDER_TYPES`](../../app/Files/PostImages.php) names — has the still rungs of its
ladder drawn by a queued job ([`DrawImageVariants`](../../app/Jobs/DrawImageVariants.php)) once the
post has committed, so the members who open it later find them made. The job is not queued under
`QUEUE_CONNECTION=sync`, `deferred`, `background` or `failover`: the first two would draw in the
posting request's own process, inside its `max_execution_time` ([runtime.md](runtime.md), "Queue"),
the third in a process spawned per picture, and the last may fall back to either, so there the first
view draws. It asks `ImageCache` for each rung as a view does and decides nothing about who may see
the picture; a rung it does not reach is drawn by its first view. The `_a` rungs are left to the
hero that asks for them, each costing about a canonical. The stills are on the cache disk for every
such picture whether or not anyone asks for them. An avatar, a header image, a group's picture, a banner and a link
card's picture are not drawn ahead, and neither is a picture stored before this ran or under another
encoder: `openpne:image-cache warm` makes canonicals only.

## Which placements animate

`ImageLadder` is the one producer of an `_a` URL, and the hero and a
[picture sticker](stickers.md#pictures) in a chat row are its readers (`AnimatedSourcesProducersTest`). What
follows holds for both.

The hero is the lone picture of a post, comment or chat row, which `ImageGrid` paints by itself.
Grid cells are crops, which have no animated form. Several single-picture posts in one feed
therefore play at once, and there is no page-wide gate. What stops it, for WCAG 2.2.2 (a moving
thing that starts on its own and runs past five seconds needs a way to stop it):

- the member's switch (`PreferenceKey::AutoplayAnimations`), shipped to the shell as the
  `autoplayAnimations` prop;
- the OS `prefers-reduced-motion` preference, read on the client, which wins over the switch;
- a guest is never started on motion: the prop is false for anyone who cannot reach the switch.

Whichever applies, the hero falls back to `fitSources`, so a viewer who takes no motion never requests
an `_a` URL and no `_a` variant is made on their account. The lightbox is not autoplay: opening a picture
is the viewer's own act, and the viewer shows the canonical, which under `imgproxy` keeps its frames
whatever the switch says — as Classic's link to the full picture always has.

## Adding a size

`allowed_sizes` is a whitelist of `WxH` targets, and an unlisted one is a 404, so a request cannot
drive unbounded generation. Each entry opens both the fit and the `_sq` crop, in the file's own format
and as WebP, under the current cache generation, since the own-format URL stays valid for whoever
still holds one. Add a size a surface actually paints, not a size that might be wanted. An entry
listed in `animated_sizes` as well opens the `_a` form, which costs about a canonical per picture — a
6 MB GIF makes a 6 MB `_a` at every size that offers it — so that list stays the fit rungs a surface
will actually animate.

## files.width / files.height

`FileUploader` records the pixel size of a raster upload from its **canonical**, the full-size
re-encode `ImageCache` keeps at the `w_h` key and draws every variant from; a first view that makes a
canonical records the same facts from the one it makes ([`ImageFacts`](../../app/Files/ImageFacts.php)),
and neither write counts as an edit of the row (`updated_at` keeps the value the upgrade imported).
Both columns are nullable, and **null means unknown** — a non-raster file, or OpenPNE 3 data (which
records no dimensions) not yet viewed or warmed. A zero side counts as unknown too, since consumers
divide by it. Consumers must handle null rather than substituting a guess: a reserved box of the
wrong shape moves the layout twice, once when it is reserved and again when the picture disagrees
with it.

The recorded size is the **rendered** size, not the container's declared one: the processor applies
EXIF Orientation as it re-encodes, so a photo shot sideways declares 4032x3024 and is recorded, like
it is drawn, as 3024x4032. Under the GD processor that needs `ext-exif` (a Composer `suggest`);
without it neither the canonical nor the size is turned upright, consistently.

`files.animated` is recorded beside the size, from the same canonical: true when a processor that
keeps frames kept more than one, false when it kept one or the format has none, null when nothing has
recorded it yet or the processor could not tell ([`AnimationProbe`](../../app/Files/AnimationProbe.php)).
A GIF over `OPENPNE_IMAGE_MAX_GIF_WALK_KB` is not walked at all, the walk costing about three times its
bytes in memory, so it stays unknown and never has an `_a`. GD keeps one frame of anything it reads,
so it cannot tell whether a GIF or WebP animates and records null for one. A fact the sidecar recorded
therefore stands under GD, which offers no `_a` URL for it. `w640_h640_a` is answered only for a file
whose `animated` is true, and 404 otherwise, unknown included — a still served under the `_a` key would
keep its ETag after the fact was recorded and stay a still in every browser that saw it.

`openpne:image-cache warm` makes the canonical of every picture that has none — a row imported from
OpenPNE 3, or one evicted from the cache disk — and records the facts of every row missing them; a
first view does the same. Whether a GIF or WebP animates is recorded only under a processor that
keeps frames. A picture the processor refuses stays refused until `warm --retry-failed`
or `rebuild` asks again. `rebuild` discards every derived file of every picture and makes the canonicals afresh; it is for bytes
that changed under an unchanged key (a GD or libvips update, a damaged cache disk), a quality or
processor change already being a new key. It discards a picture's files only once the new canonical
is in hand, and a short streak of refused writes or processor outages ends the run, since a full
disk would otherwise empty the cache. A row stored under an image type this version does not show
as a picture (`image/bmp`, which OpenPNE 3's unvalidated API upload could write) is counted as
unshown and listed.

`openpne:image-cache prune` gives disk back. Alone it deletes what no view reads again: the directories of
encoders no longer in use (a change of quality, processor or generation) and the temporary files of writes
that died. With `--days=N` it also deletes the canonicals made more than N days ago. A canonical is about
as large as the stored picture, several times all the sizes drawn from it together, and once those are drawn
it is read only for the full size; the next such view makes it again, at the cost of one decode, and it then
stays for N days more. The age is that of the file, since nothing records a read: the fast path answers
without the framework, and a filesystem's access times are often off. The sizes themselves are kept
whatever their age. A canonical whose stored bytes are gone is kept, and so is a refusal's marker; one made
under higher limits than the present ones is deleted like any other and then refused, so raise the limits
first. `warm` makes every missing canonical, so a site that prunes them does not also run it by schedule.

## Upload size

Every image upload is held to one per-file cap, [`UploadLimit`](../../app/Files/UploadLimit.php)
(`OPENPNE_IMAGE_MAX_UPLOAD_KB`). The admin forms are held to it by the same rule as the member forms.

A stored image has a second pair of caps, [`ImageSourceLimit`](../../app/Files/ImageSourceLimit.php),
on what the processor will read and decode, whatever the upload rules were when the bytes arrived — a
row imported from OpenPNE 3 met none of them ([security](security.md), "Decoding an upload"). Under
`imgproxy` the default pixel cap is the sidecar's own budget (`ImageIntake::SIDECAR_MEGAPIXELS`), so a
sidecar of the operator's own must keep `IMGPROXY_MAX_SRC_RESOLUTION` at that value, the app having no
way to tell when it differs (`ImgproxyBudgetTest` holds the shipped ones). The per-side limit
(`OPENPNE_IMAGE_MAX_DIMENSION`) applies only where the decode is in-process; the sidecar takes a 48 MP
photo whole, whose JPEG canonical can then outgrow the source byte cap and be refused until it is
raised. What PHP reads from a HEIC header is the primary image's coded size before any cropping; a
format only the sidecar decodes (HEIC, HEIF, AVIF) whose header PHP cannot read is left to the
sidecar's budget.

PHP's ini limits are not folded into the upload cap, because they belong to the deployment and
differ between the FPM pool that serves uploads and the CLI that runs tests and commands. The size
a member is told, the largest PNG the browser sends without re-encoding (other formats also stop at
`passthrough_kb`), and the size it refuses at pick time are the smaller of the cap and
`upload_max_filesize` as read inside the web request (`PhpUploadLimit`), the limit where PHP itself
receives the upload body; a re-encoded picture is written smaller until it is under both, and
`post_max_size` is not read. Those limits, and the reverse proxy's, are prerequisites the operator sets alongside the cap, and the
shipped `docker/` stack sizes them for the default only. `upload_max_filesize` must be at least the
cap: above it PHP discards the file before validation runs, and the form reports a failed upload
rather than the size. `post_max_size` bounds the whole request, and a compose form carries up to
`PostImages::MAX_IMAGES` files plus its fields, so it must hold the cap times that count with room
for the rest; over it the answer is a 413 from `ValidatePostSize`: Modern keeps the form and says it is too large,
Classic gets a page that sends the member back (`errors/4xx.blade.php`). The proxy's body limit (nginx `client_max_body_size`, 1 MB unconfigured) sits in front of both
and fails the same way, out of the app's sight.

### Shrinking in the browser

The Modern pickers (`images-field.tsx`) and Classic's file inputs (`image-shrink-classic.ts`) re-encode a
picture on the member's device before it is sent, through a canvas, when it is over either of the thresholds
[`ImageUploadPolicy`](../../app/Files/ImageUploadPolicy.php) derives from
`openpne.images.browser_shrink.as_picked_edge` (a side) and `passthrough_kb`.

Losing pixels blurs text and line art more than the JPEG quality does, and a screenshot scaled by a few
percent even comes out heavier than it was. Such pictures are light at their own size, so a picture the
server can decode whole (`ImageUploadPolicy::whole()`) is first written at that size, and stays so up to
`whole_jpeg_kb` or `whole_png_kb`. One over it, as most photos are, is scaled to `max_edge` on its long
side, or, where PHP's memory does not hold a square of that edge, to `as_picked_edge`. Whatever its shape,
a picture that would then still count more pixels than the processor takes (`ImageUploadPolicy::pixels()`),
or one light enough to go as picked that does, is scaled until it does not. A PNG over it with no
transparency is written as a JPEG instead, by the same two steps; one with transparency is scaled to
`as_picked_edge`, where a cut-out photo still fits the upload cap as a PNG. The check reads a small copy, so
a clear spot of a few pixels in a large picture can be missed.

An elongated picture, a flyer or a long screenshot, would come out of `max_edge` too narrow for its text to
be read, so it is scaled to `elongated_short_edge` on its short side instead, as long as its long side stays
within `elongated_long_edge`, which the policy brings down to what the processor decodes. A PNG that still
comes out over the upload cap is written as a JPEG whatever it held, a transparent one on white, and a JPEG
over it is written smaller until it fits. What survives the canvas is pixels alone: the EXIF block, GPS
included, does not, and a wide-gamut profile lands on sRGB. Sent as picked, with whatever metadata they
carry, are a GIF, an animated WebP where the processor keeps frames (elsewhere it is shrunk to a still, the
only form of it the server reads), a picture of an accepted type within both thresholds, and a PNG within
`as_picked_edge` on both sides up to the smaller of the upload cap and PHP's: its re-encode gains nothing, a
canvas writing an unoptimised PNG. Such a PNG reaches the proxy and PHP at its own size, so their limits
must admit the cap. The canonical strips metadata on the way out ([security](security.md), "Inline delivery
is re-encoded"); the stored bytes keep it.

`SnsSettingKey::ImageUploadBrowserShrink` off ships null for the thresholds: every picker then sends the original,
save the area a member chooses below, and the upload rules answer it. The switch is for a site
whose members want their pixels kept.

A submit made while a shrink runs waits for it and is then made again from the same button
(`requestSubmit`; where a browser has none, the original goes up). In Modern this is `useSubmitHold`,
which the pickers apply to the form around them. What is sent another way than by a form's submit has to
wait itself: the message draft does through `ImagesField`'s `onBusy`, and the chat composer takes the text
at the press and waits inside the send. Setting out for another page drops what waits in a form. A page
that holds other actions back while its form is on its way does so from the pick on (`onBusy`), since the
form may then go by itself. An Inertia form
clones its data whenever one field is written, files included, so a shrunk file finds the one it
replaces by its place or its name and size, not by identity.

A Classic view with a file input includes `partials.classic-image-shrink`, which ships the same
thresholds and holds a submit the same way: the full-page POST a refusal answers would come back
without the picked files.

### Choosing the area

The Modern avatar, group picture and header image pickers (`cropped-pick.tsx`) open the picture in a
fixed-ratio frame and send only the area the member confirms, written by a canvas at most
1500×500 or 640×640 and never enlarged: the crop is the member's choice of what is shown, which a
server crop would have to guess. It is written whatever the shrink switch says, with the `crop`
quality and image cap the policy ships apart from `shrink`. A GIF, an animated WebP and a picture
the browser cannot decode skip the frame and take the shrink path above; the server's square crop
still frames them, as it frames every one of these pictures whatever ratio arrives.
From the pick until a framed picture's area is written the form holds no file, and `SingleImageInput` marks its
input invalid, so the browser's own validation holds the submit of whatever form is around it.
A form that holds the picture alone (the avatars and the header images) is sent as the area is confirmed;
its upload button is for a picture that skipped the frame, and for another try.

### Dropping and pasting

The Modern pickers take a dropped picture, and the composers an image-only paste, through
`useDropTarget` and `lib/file-drop.ts`; `app-shell.tsx` keeps a drop outside any target from opening
the file in the tab over the draft.

## Processing

Every decode goes through [`ImageProcessor`](../../app/Files/ImageProcessor.php), chosen by
`OPENPNE_IMAGE_PROCESSOR`. `gd`, the default, decodes in the PHP process and needs nothing beyond
`ext-gd`; `imgproxy` hands the bytes to an [imgproxy](https://imgproxy.net) sidecar the operator runs
([`ImgproxyImageProcessor`](../../app/Files/Imgproxy/ImgproxyImageProcessor.php)). Both are held
to one contract test: no source metadata survives a re-encode, EXIF Orientation is applied, a variant
is a still unless its URL asks for the frames with `_a`, and a header over the processor's own limits
([`ImageIntake`](../../app/Files/ImageIntake.php)) is refused before anything is decoded. What differs:

| | `gd` | `imgproxy` |
|---|---|---|
| Formats read | JPEG, PNG (an APNG read as one whatever PHP's libmagic names it, [`SniffedType`](../../app/Files/SniffedType.php)), GIF, WebP | those, and HEIC / HEIF (answered as JPEG) and AVIF (answered as WebP, the format a browser and the MCP tools can take everywhere) |
| Source limits | a per-side and a pixel limit, each row counted as GD allocates it; a header PHP cannot read is refused | no per-side limit; a header PHP cannot read is refused too, unless the bytes are a format only the sidecar decodes (HEIC, HEIF, AVIF) |
| Colour | the ICC profile is dropped, so a wide-gamut photo shifts | converted to sRGB |
| Animation | every output is a still, and an animated WebP is refused outright by `GdImageProcessor` | a GIF or animated WebP canonical keeps up to `ImgproxyImageProcessor::MAX_FRAMES` frames within the sidecar's pixel budget in total, over that a still, and so does a fit variant asked for with `_a`; an APNG is a still under both, libvips reading its first frame like libpng |

The sidecar's memory grows with the pixels it decodes at once. Measured on imgproxy v4.0.25 making a
canonical of a still picture, a GIF peaks at about 17 bytes a pixel (over 800 MB at 50 MP) and a JPEG
at about 4, and decodes running together take up to the sum of theirs, so a memory limit on the
container has to hold `IMGPROXY_WORKERS` pictures at the pixel limit (the compose file sets neither);
over it the container is killed and every picture in flight fails. The pixel limit is
`IMGPROXY_MAX_SRC_RESOLUTION`, counted over every frame kept of an animation while
`IMGPROXY_MAX_ANIMATION_FRAME_RESOLUTION` is 0 (imgproxy's default and the compose file's; above 0
each frame is held to that value instead of the total, and the pixels decoded at once are no longer
bounded by it). `OPENPNE_IMAGE_MAX_SOURCE_PIXELS` is checked against what PHP reads from a header —
one frame of an animation, nothing of a sidecar-only format whose header it cannot read — so to
lower what the sidecar decodes, lower `IMGPROXY_MAX_SRC_RESOLUTION` to the same number in
megapixels (25600000 is 25.6). The app does not send its limit with each request
(`max_src_resolution`), because that option overrides the sidecar's setting upwards as well as down
and the app cannot read the sidecar's setting.

Switching changes the encoder directory of every cache key, so each picture is made afresh on its next
view or by `openpne:image-cache warm`; `prune` reclaims the old directories. After a switch to
`gd`, a picture only the sidecar could read (a HEIC; an AVIF unless the host's GD was built with AVIF
support) is refused on its first view, a marker under GD's own encoder directory; it is served again
after a switch back.

A raster row's `files.type` is its canonical's type, what `/file/{name}` and the `w_h` original answer
— a HEIC upload is stored as `image/jpeg`, an AVIF as `image/webp` — while the stored bytes keep their
own container and `original_filename` its extension. A processor is therefore handed the row's type as
a record, not a promise: it judges the bytes themselves, and the admin raw route labels them by what
they are. The upload rules take their types from the same intake, so the `<input accept>` list
(`image_upload_accept()`) offers HEIC and AVIF only where they will be read; with them absent, iOS
transcodes a HEIC to JPEG itself.

**Transport.** The app writes the bytes to the `image_spool` disk (`storage/app/image-spool`,
world-readable because the sidecar runs as another user), asks the sidecar for
`local:///<prefix><name>` over a URL signed with `OPENPNE_IMGPROXY_KEY` / `OPENPNE_IMGPROXY_SALT`
(the sidecar's own `IMGPROXY_KEY` / `IMGPROXY_SALT`), reads the answer into a capped sink, and deletes
the spooled file. No route of this app serves stored bytes to the sidecar, so it needs no path back to
the app, and the app dials nothing but this one address. `OPENPNE_IMGPROXY_SOURCE_PREFIX` is the spool
directory's path under the sidecar's `IMGPROXY_LOCAL_FILESYSTEM_ROOT`, blank when that root is the
spool itself as in the compose file, and `<site>/` where one sidecar serves several sites from a root
that holds a directory per site. The spool directory itself may be a symbolic link to such a place
(`ImageSpoolSymlinkTest`). What keeps one site's spool from another's is the directory: no read bit
for other users (the sidecar's user needs only the execute bit), and the random name a file lives
under for a few seconds. A sidecar of the operator's own needs three settings besides the key and
salt: `IMGPROXY_LOCAL_FILESYSTEM_ROOT`, `IMGPROXY_ALLOWED_SOURCES=local://` and
`IMGPROXY_ALLOW_SECURITY_OPTIONS=true` — the last because every request states its own frame budget
with `max_animation_frames`, so the sidecar's default of a single frame does not apply, and it is safe
because only the holder of the key can sign a request. Every request also asks for metadata,
colour-profile and copyright stripping and auto-rotation, so the sidecar's defaults for those do not
matter either.

**What an answer means**, measured on imgproxy v4.0.14 (its documentation specifies only the 429):

| imgproxy answers | when | the app |
|---|---|---|
| 200 | processed | keeps the result |
| 422 `Invalid source image` | not an image; over `IMGPROXY_MAX_SRC_RESOLUTION`, counted over every frame kept of an animation; over `IMGPROXY_MAX_SRC_FILE_SIZE` where an operator set one | refuses the picture, remembered as a refusal — a GIF or WebP canonical is first asked for again as a still |
| 500 `Internal error` | libvips could not load the bytes (a PNG with no pixel data), or could not this once | an outage: `/health` cannot tell the two apart, so nothing is remembered and the next view asks again |
| 200 running past the cap | a re-encode that outgrows it | the transfer is cut; a canonical (capped at the source limit) is refused, as the limit would refuse it anyway, and a variant is an outage |
| 429, 503, other 5xx; no connection; timeout; a 200 whose bytes are not the format asked for | overloaded, down, or a proxy in front of it | an outage: 503 to the viewer, nothing remembered, an error logged |
| 403, 404, other 4xx | wrong key or salt, the spool not visible, an option this imgproxy does not know | an outage, logged: the operator's to fix |

libvips is more tolerant than GD: a PNG with garbage pixel data decodes to *something* under it and
is refused by GD. Both read a truncated JPEG and a PNG whose ancillary chunk fails its CRC at their
full size, and the contract test pins what both read and what both refuse. An outage on the upload
path is shown to the member as a temporary failure; on a read it is a 503 with `Retry-After: 30`
([`bootstrap/app.php`](../../bootstrap/app.php)), and every canonical already made keeps being served.

**A sidecar that does not answer** holds the PHP process that asked for `OPENPNE_IMGPROXY_TIMEOUT`
(20 seconds), and a page asks for many pictures at once: with five processes, twelve pictures kept the
login page waiting for 40 seconds. So once a request has run into the time limit, only two processes of this
server ask at a time ([`SidecarPatience`](../../app/Files/Imgproxy/SidecarPatience.php)), until one is answered,
whatever the answer, or ten minutes have passed. Another waits half a second for its turn and is then the
outage above. A connection refused at once costs nothing and does not count.

## Drawing once

A request that misses a canonical or a variant takes the cache key's lock before drawing it, or waits
for whoever holds it ([`ImageDrawLock`](../../app/Files/ImageDrawLock.php)): an OS `flock` on one of
a fixed set of files under `storage/framework/image-locks/`, chosen by the key's hash, one set for
canonicals and another for variants, so a variant's holder waiting on its canonical never waits on
itself. The holder looks at the cache again, draws, stores, and does what a draw does (the `files`
facts, the check for a delete that committed meanwhile) before letting go. A lock goes when its
process ends, a kill included, so no lock has an expiry. No caller of `ImageCache::bytes()` or
`canonical()` holds a write transaction, the holder's own writes otherwise waiting on it.

A request that finds the lock taken waits, and never takes it. Lock files are shared across keys, so
what a waiter acts on is its own key: once the lock is let go, or a holder that stored nothing leaves
a note naming the waiter's key, the waiter reads the cache and, finding nothing, draws for itself
without the lock. It also re-reads its own key from the cache while it waits, so a holder of another
key is not waited out once this one is placed; while its key is still missing, holders of other keys
taking turns on the file can keep it waiting until the deadline. The wait is bounded from the first
miss of an `ImageCache::bytes()` or `canonical()` call — a variant's wait and its canonical's share
it — and ends in
`ImageDrawBusyException`, an `ImageProcessorUnavailableException`: a 503 with `Retry-After: 30` to a
viewer, a stop to `DrawImageVariants`, a tool error to MCP, the default icon from `AppIcon`. It bounds
the wait, not the answer: a holder draws for as long as it takes.

Not covered: `openpne:image-cache warm` / `rebuild` and an upload's write-through draw without the
lock; the waiters sent to draw by a let-go or a note draw alongside each other, and may overlap a new
holder of the same key; web servers that do not share `storage/` draw once each; a filesystem whose
`flock` does not exclude across processes (NFS) goes undetected.

The lock holds only where the web server, the queue worker and the CLI open the same files: run them
as the same user, and do not delete or replace `storage/framework/image-locks/` while the site runs.
When a lock file cannot be made or opened (one another user made), or `flock` fails other than by
being taken, the call draws without the lock and the failure is reported.

## A picture that did not come

Every picture is a request to PHP, and a page of a list asks for dozens at once. Many shared hosts
let a site have a few PHP processes and refuse what comes beyond them at once, with a 503 or 508
of their own, so some pictures of such a page fail while the page itself is fine. The browser does not
ask again. [`installRetryImages()`](../../resources/js/lib/retry-images.ts) does, on Modern, Classic
and the admin panel: a second later, one picture after another, and once more five seconds after a
second failure. A picture that is really gone costs those two requests. Pictures of other sites are left
alone. A component that shows something else in place of a failed picture asks `isLoadedAgain()` first.

## What a power cut leaves

A derived file is written beside its place and renamed into it, without an `fsync`, as it can be drawn again. A file
system such as ext4 can then keep the rename and lose the bytes, and the file is there and empty. An empty file is
therefore a miss everywhere the cache is read, the fast path included, and the next view draws it anew. Taken for a hit,
the pictures posted in the last seconds before the cut stayed blank for good, though their stored bytes were safe.
The generated icon is drawn by an administrator's browser and not here, so an empty one is asked for again
(`GeneratedIconRaster::lost()`).

## Cache keys and browser caching

A variant's cache key ([`ImageTransform::cacheKey`](../../app/Files/ImageTransform.php)) carries the
file's directory, the geometry, the format answered, the generation, and the encoder — the
processor, the quality, and whether `ext-exif` is present — so any of those changing is a new
variant, not a stale one. The key does **not** carry library or host versions (intervention/image,
GD, libvips, their codecs): a change there has to bump `ImageTransform::GENERATION`. Adding a
segment to the key is itself such a change: every variant regenerates on its next request, and the
superseded files stay on the cache disk until `openpne:image-cache prune` or `rebuild`, or until their File is
deleted.

Every inline raster answer — `/cache/img/…` variants, the `w_h` original, `/file/{name}`, the banner
and public routes — carries the canonical's or the variant's key hashed as its `ETag`
(`ImageTransform::etag`), so clearing the cache disk does not reach a browser: the bytes remade
under the same key revalidate as unchanged. A
non-raster attachment and the admin raw route carry the file token hashed (`FileResponse::etag`),
whose bytes never change. Each is checked after the route's own gate (`FilePolicy`, or the
administrator gate on the raw route) and before any bytes are read. The link-card image route carries
no validator (it is `no-store` by design).

A variant URL the app writes carries `?v=` (`ImageTransform::version()`, a hash of the parts of the
cache key that are not in the path), and `/cache/img/…` answers `private, max-age=31536000, immutable`
only while `v` is the current one — revalidating every image would cost a PHP request each. A URL
without it (an OpenPNE 3 link) or with a superseded one gets `private, max-age=86400`: the same path
may be answered with other bytes after a generation or encoder change, and the pages written since
carry the new `v`. Bytes remade under an unchanged key — `rebuild`, or a library change without a
generation bump — do not reach a browser that holds the old ones. A viewer who loses access to a
picture keeps the copies their browser already holds for as long as it keeps them; `FilePolicy`
governs every request the application answers, and [the fast path](#the-fast-path) answers the rest.

## The fast path

A generated variant costs a whole framework boot to serve, which on a small host is most of the time a
page of pictures takes. So a variant URL the app writes for a signed-in member carries a signature,
and [`bootstrap/image-fast-path.php`](../../bootstrap/image-fast-path.php), called from
`public/index.php` ahead of the autoloader, answers it from the cache disk when everything below
holds. Anything else — and any doubt — falls through to the application, whose route and `FilePolicy`
are unchanged.

**Signing.** `File::thumbnailUrl()` builds variant URLs and asks
[`VariantUrlSigner`](../../app/Files/VariantUrlSigner.php), which signs only when the viewer is a
member signed in on the member realm with a session and `FilePolicy` lets that member view the file
now — so not for a guest, the admin realm or a token request. This check matters: pages draw URLs for
files their viewer may not see (the avatar of someone who blocks them) and rely on the route to refuse
them. A serializer hands the policy the owner rows it already holds (`FileOwners::note()`), so signing
adds a fixed number of queries to its page; a surface that draws a file whose owner it has not noted
gains at least one read an owner. Code that runs with that member still set, a queued job run inline
included, signs as the page would. The admin panel draws a member's file only through its raw route
(`AdminFileController`), which the administrator gate guards instead of `FilePolicy`.

**The signature** is an HMAC over `<format>/<geometry>/<name>`, `v` and the image cookie's value,
under a key derived from `APP_KEY`. It has no expiry, so the URL is stable and the year-long browser
cache keeps working; what ends it is the cookie. A login therefore changes every signed URL, and the
browser fetches each picture once more under its new one.

**The image cookie** (`ImageFastPath::cookieName()`, `__Host-` prefixed where `session.secure` is on)
holds random bytes. The value is kept in the member's session and only sent in the cookie: a URL is
never signed for a value the request brought, which without the `__Host-` prefix another host of the
same site could have planted. It is host-only whatever `session.domain` says, `HttpOnly`,
`SameSite=Lax`, exempt from cookie encryption so the check can read it, and expires when the session
cookie of the same response does ([sessions.md](sessions.md), "Lifetimes"). A member login replaces
it whether or not the fast path is on, and each page a member asks for renews it; a member logout, and the sign-out the guard or `auth.session`
forces on a revoked device, expire it.

**The published file.** [`ImageFastPath::sync()`](../../app/Files/ImageFastPath.php) writes
`storage/framework/image-fast-path.json` — the derived key, `APP_URL`'s host, the cache disk's root,
the encoder directory, `v` and the cookie's name — mode 0600. It runs on every web request, when the
signer is first used, and from `php artisan openpne:image-fast-path`. Where the fast path cannot
apply the file is removed and nothing is signed: `OPENPNE_IMAGE_FAST_PATH=false`, a cache disk that
is not a local one, or an `APP_URL` with no host. A file that cannot be removed keeps answering, so
the command fails and each web request reports it.

**The check** answers only a `GET` or `HEAD` with no `If-None-Match`, whose `Host` is the published
one, whose path ends in a sized variant (not the `w_h` canonical) of a file whose name is only
letters, digits, `_` and `-`, whose `v` is the published one, whose cookie is present, and whose
signature matches. Every input is checked for type, length and alphabet first and any error is a
fall-through; a variant not yet generated is the application's to answer. The response carries the
application's `Content-Type` and `ETag`, `nosniff`, and the year-long `immutable` cache, and none of
the page-oriented headers `SecurityHeaders` adds.

What follows from deciding at render time rather than at fetch time:

- A signed URL is of no use without the image cookie of the browser it was drawn for.
- A viewer who could see a picture when a page was drawn can fetch its variants for as long as their
  browser sends the image cookie's value, whatever changed since: a block, a group left, a narrowed
  audience, a feature switched off, or `files.animated` recorded as false after an `_a` variant was
  made.
- The check compares the cookie with the signature and keeps nothing per member or session.
  Expiring or replacing the cookie ends this for a browser that obeys it; a member who kept the value
  can send it again with the URLs signed for them, after a logout too. Those URLs stop being answered
  when the File is deleted ([file-storage.md](file-storage.md), "Deleting a file"), and for as long
  as the published `v` or `APP_KEY` differs from the one they were signed under.
- A device whose session row was removed (the device list, an administrator) keeps its image cookie,
  so the same holds for it until it next asks for a page, that cookie expires or a member signs in there. So does a browser
  that receives a response signed before a logout after the logout's own.
- Switching the fast path off takes effect at the next request the application answers, or when the
  command is run. While workers of two releases share a storage directory each rewrites the file, and
  a URL that does not match the file of the moment falls through.
- Whoever can read the published file can sign any generated variant for their own cookie.

## Classic is not part of this

A Classic `<img>` carries no width or height, so the variant it requests *is* the rendered size and
changing it moves the layout. Classic asks for the sizes OpenPNE 3 painted, whole and in the file's own
format: the 120px fit for the pictures of a diary, a board or a message, the 600px fit, which the column
narrows, on the timeline and in talk, and the 48px fit in the activity box. Avatars and group pictures
stay square crops.
