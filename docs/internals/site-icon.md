# Site icon

The icon a site shows in the browser tab, on the home screen and on an installed app. Nothing is
shipped in `public/`: every icon is either an upload or made from the brand color and the site name.

## Three states

[`SiteIcon`](../../app/Files/SiteIcon.php) resolves them from `brand_favicon_file` (a
`files.name` token) and `brand_favicon_fallback`, both set on the
look editor ([look-editor.md](look-editor.md)). Both shells render the same
partial (`resources/views/partials/site-icons.blade.php`), and the admin panel follows.

| State | When | Tab (`rel="icon"`) | `/favicon.ico` | Home screen, manifest, push |
|---|---|---|---|---|
| uploaded | a token is set | the upload | redirect to the upload | derived from the upload ([`AppIcon`](../../app/Files/AppIcon.php)) |
| generated | no token, fallback `generated` | `/favicon.ico` (32×32) then `/favicon.svg` | the generated ICO | the generated icon (`/site-icon/{size}.png`) |
| none | no token, fallback `none` | no link | a bare 404, cacheable | the generated icon |

`none` reaches only the tab icon: it keeps what OpenPNE 3 showed, which had no manifest or push
icon to keep. A `public/favicon.ico` left over from an earlier release shadows the route under
`try_files`, so a deploy that overlays a release must remove it, and a web-server rule that answers
`/favicon.ico` or image extensions itself hides the routes the same way.

## One picture for all of them

The look editor takes a picture of any shape and makes the square PNG that is stored, in the administrator's browser
([`look-pictures.ts`](../../resources/js/admin/look-pictures.ts)): 512×512, continued with the plain color or the
transparency of its edges, or cropped to the middle where they have neither, as in a photo. A square PNG of 512 to 1024
within the cap goes up as picked. A picture under 192 is not enlarged: it stays the tab icon, and the sizes it cannot fill
fall back to the generated icon, which the editor says.

[`IconLooks`](../../resources/js/admin/components/icon-looks.tsx) draws the result beside the field, where members meet it.
It repeats the rules of this page in CSS, so a change to one of them has to be made there too.

The manifest lists the generated icon as `maskable` as well: it fills its square and keeps the letter in the middle, so
Android cuts it to its own shape. An upload carries no such promise, and Android sets it on white, smaller.

## The generated icon

[`GeneratedIcon`](../../app/Files/GeneratedIcon.php) draws the SVG from the brand color (the
built-in one when unset) and the initial of the site name, by the same rule as the Modern brand mark
([`Initial`](../../app/Support/Initial.php) is the server twin of `computeInitial` in
`resources/js/lib/identity-mark.ts`). A raster letter needs a font, and none is shipped, so the raster
forms — the ICO and the home-screen PNGs — are drawn by an administrator's browser: every admin page
carries what to draw while a raster is missing (`iconRaster`), the answer to a save included, and
[`draw-icon-raster.ts`](../../resources/js/admin/draw-icon-raster.ts) draws the SVG onto a canvas
in each size with the fonts of that administrator's machine and posts the PNGs to
`/admin/site-icon/raster`, which [`GeneratedIconRaster`](../../app/Files/GeneratedIconRaster.php)
keeps on the image cache disk. The 32 px one keeps the rounded corners and
the larger ones are square, since iOS rounds the apple-touch-icon itself. Until a raster for the
current color and name exists — a fresh install before its first admin visit, a renamed site until
the next — the routes answer with a square of the brand color and no letter, cached for minutes
rather than a day. The `none` state draws too: its home screen shows the generated icon.

Every generated URL carries `v`, the icon's version. The one exception is an upload that cannot fill
a size (too small, refused, or the processor down), which answers with the generated icon under the
upload's own URL for the day it is cached; a changed brand color or a later draw replaces it in
place. The panel therefore draws while a favicon is uploaded too: the save that stores the upload discards
the drawn rasters, the next admin page draws them again, and the save that takes the upload away keeps them.
