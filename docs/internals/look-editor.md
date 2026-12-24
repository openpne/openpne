# The look editor

*Settings → Site look settings* (`/admin/look`) sets how the Modern screens look: the color, the logos, the site
icon, the home's notice, page and order of blocks, and the login message. The settings stand beside a preview, which is
the page itself with the unsaved values laid over it.

[`LookScreen`](../../app/Admin/Look/LookScreen.php) reads the settings,
[`LookController`](../../app/Admin/Http/LookController.php) answers and saves, and
[`look.tsx`](../../resources/js/admin/pages/look.tsx) draws it without the admin sidebar. A save sends only what was
changed, so two administrators at once do not undo each other, and it is one transaction and one entry in the operation
history. A refused picture keeps the whole save from being stored.

What counts as changed is judged in [`look-history.ts`](../../resources/js/admin/look-history.ts) against the settings
the draft started from. Newer ones reach an open page through a refused save or the browser's Back. The draft and the undo
steps then move onto them together with that starting point; without that, the next save would take another
administrator's logo or notice away.

A picture is made ready in the browser as it is chosen, and a save waits for it. A logo over 1.5 MB is written again at 1024
pixels or less, so that four of them and the icon pass PHP's default `post_max_size`; a site that keeps uploads as picked
(`image_upload_browser_shrink` off) sends them as they are, and a GIF or an animated WebP always goes so. The icon is described in [site-icon.md](site-icon.md).

A `classic_only` site has the color and the icon there, which Classic uses too, and no preview. The other settings are
neither shown nor saved, so what is stored survives a later change of the mode.

## The preview

`/admin/look/preview?page=issue|whats_new|login` runs the page's own controller in the member app's root view, behind the
panel's gate. The administrator meets the home as themselves, so the preview shows what they may read and no more.
Either home is drawn as if `/` served it, whichever does.

It is the one page a frame may hold, and only a frame of this site
([`SecurityHeaders`](../../app/Http/Middleware/SecurityHeaders.php)); every other response keeps `DENY`. It withholds
what an operator or a package inserts into the member pages, as the admin's own root view does, because a script there
would run beside the panel. A guest gets a 403 there and not the login, which would come back to the preview as a page of
its own. A site that styles its pages through such an insert sees them unstyled here.

[`look-preview.ts`](../../resources/js/lib/look-preview.ts) runs inside the frame and is loaded there alone. It takes the
draft from the editor by `postMessage`, from this origin only, and replaces the page's props with it,
so nothing reloads. Presses, keys and visits are swallowed: trying the preview can neither leave the page nor send
anything. It takes the page's own address before the router starts, or each preview would be a step for the browser's
Back. A press on an element with `data-look` opens the setting of that name in the editor.

The notice and the login message are printed by the server (`POST /admin/look/render`) a moment after the last key, so
the preview shows what the sanitizer leaves.

## The order of the home

[`HomeBlocks`](../../app/Features/Home/HomeBlocks.php) names the blocks of each home that can be moved or left out, in the
order they ship in. `home_blocks` stores only a page that differs from it. A block that an update adds is not in a stored
order, and stands where it ships; one that an update removes is ignored. The notice, what waits for the
reader and the first steps are not in the list and always lead.

Leaving a block out hides it from the page. It is no permission: what it lists can still be read where it lives.

To add a block, name it in `HomeBlocks::SHIPPED`, give it to `<HomeBlocks>` on its page, and name it in `BLOCK_NAMES` in
`look.tsx`. `HomeBlocksTest` fails on one that is missing from either.
