# Classic compatibility

The Classic surface is not "the old UI". It is the compatibility contract that
lets an existing OpenPNE 3 site move to OpenPNE 4 without breaking its members'
links, its rendered HTML, or its admin-configured look. Three things are
guarded:

- URL compatibility
- rendered HTML / CSS / JS compatibility
- admin design-customization compatibility

Modern is the long-term product surface. Classic compatibility must never become
a design constraint on Modern: Classic is a compatibility runtime, Modern is the
future experience. How the two share business logic is in
[feature-modules.md](feature-modules.md); this document is about what the Classic
adapter must preserve. The adapter holds no business logic: presentation compatibility (legacy
redirect targets, template variables, HTML id/class hooks, OpenPNE 3-equivalent flash/validation
keys) stays in it, and the domain rule behind it stays in the feature module.

## URLs are canonical, not Classic-only

An OpenPNE 3 URL is treated as an OpenPNE 4 **canonical** URL candidate, not as a
"Classic URL". A canonical route (`/diary/123`) is served as Classic or Modern by
[`SurfaceResolver`](../../app/Support/SurfaceResolver.php); the URL itself does not
change when the surface does.

- A canonical route SHOULD reuse the OpenPNE 3 URL.
- When product/security/HTTP semantics justify a new canonical URL, the OpenPNE 3
  URL is kept as a **compatibility URL** that redirects (301 when the move is
  permanent, 302 when a future module may reclaim the URL) or resolves to the same
  content, and the canonical↔legacy relation is recorded in the route parity
  ([`RouteParity::compatRedirects()`](../../app/Compat/RouteParity.php)) — e.g. the OpenPNE 3
  access-block URL `/member/config?category=accessBlock` 302s to the canonical `block.list`.
- Persisted and outbound URLs — saved links, mail, notifications — use the canonical URL.
- `/m/*` — the transition-era Modern URL space — is retired. The whole prefix
  permanently redirects (308) to the canonical URL, and no route or code emits a `/m/` URL
  (`RouteSpaceGuardTest`, `MPrefixLiteralGuardTest`).
- A Modern page links and POSTs to the canonical URL, never to a `/community*` compat URL: those
  are GET-only redirects (`ModernCanonicalUrlGuardTest`).

## Response selection

`SurfaceResolver::resolve()` chooses Classic or Modern per request under the `surface_mode`
setting ([feature-modules.md](feature-modules.md#surface-selection)). The URL carries no surface.

Under `modern_only` the Classic surface is never served, so its operator configuration
(the "Appearance (Classic)" admin settings) and the member config page's surface picker
are hidden — no one is shown a Classic option they cannot use. `classic_only` is the mirror: the
Modern surface is never served, a phone client included, the picker is hidden the same way, and a
page with no Classic twin answers 404
([feature-modules.md](feature-modules.md#classic-only)).

The root (`/`) is the canonical OpenPNE 3 `member/home`, and `/member` aliases it
([home-issues.md](home-issues.md#routes)).

## Rendering compatibility

The Classic adapter reproduces the OpenPNE 3 output hooks that existing themes and customizations
depend on: the `<body id="page_{module}_{action}">`, the `secure_page` / `insecure_page` body
classes, `LayoutA`–`LayoutE`, `localNav`, gadget slots, and the `opSkinBasicPlugin` /
`opSkinThemePlugin` CSS hooks. Where OpenPNE 3 drew a part through a shared partial, one Blade
component reproduces it; the id and the layout letter come from the route parity:

- The body id is derived from the route parity
  ([`RouteParity::bodyId()`](../../app/Compat/RouteParity.php)) and passed to the view as `pageId`,
  so the controller holds no copy and the id stays faithful to what OpenPNE 3 emitted.
- The parts frame (`_partsLayout.php`) is
  [`x-classic.parts`](../../resources/views/components/classic/parts.blade.php); new page parts must
  not hand-write the nesting, and the hand-written boxes that predate it are a locked set
  ([`ClassicPartsFrameGuardTest`](../../tests/Unit/Views/ClassicPartsFrameGuardTest.php)). Body
  markup stays with the caller because it is per kind in OpenPNE 3. Confirm screens had no one
  shape there, so each reproduces the one its own OpenPNE 3 screen used; the `form`-kind delete
  confirms passed OpenPNE 3 no `body`, so their question text is an OpenPNE 4 addition in bare
  markup.
- The paged member/community grid (`_partsPhotoTable.php`) is
  [`x-classic.photo-table`](../../resources/views/components/classic/photo-table.blade.php),
  bracketed by [`x-classic.pager`](../../resources/views/components/classic/pager.blade.php). It
  stays a separate implementation from the gadget grid
  ([`x-gadget.nine-table`](../../resources/views/components/gadget/nine-table.blade.php)) because
  OpenPNE 3 keeps `_partsNineTable.php` and `_partsPhotoTable.php` as diverging twins.
- The paged search-result list (`_partsSearchResultList.php`) is
  [`x-classic.search-result-list`](../../resources/views/components/classic/search-result-list.blade.php).
  The diary feed hand-writes this band instead of calling the component, as `listSuccess.php` does.
- The `#Layout{A..C}` letter — OpenPNE 3's `setLayout` / `view.yml` / `decorate_with` choice — is
  resolved per screen by [`RouteParity::layouts()`](../../app/Compat/RouteParity.php), defaulting to
  OpenPNE 3's global `layoutC`; gadget pages (home / profile / login) instead pass the
  admin-configured layout's letter. Letter and columns are coupled by the skin CSS — `#Left` floats
  only under `LayoutA` / `LayoutB` — so a two-column screen must declare `A`/`B`
  (`RouteParityLayoutTest`).

Modern does **not** inherit any of these. It uses its own theme primitives and
Inertia props. Pulling `LayoutA`–`LayoutE` or `dparts` into Modern erodes the
reason Modern exists.

### Default skin

The Classic shell ([`layouts/classic.blade.php`](../../resources/views/layouts/classic.blade.php))
reproduces the base OpenPNE 3 `pc_frontend` layout DOM. The OpenPNE 3 default skin
(`opSkinBasicPlugin`) is vendored verbatim and served statically from
[`public/opSkinBasicPlugin/`](../../public/opSkinBasicPlugin) through a plain `<link>`; like every
script and stylesheet the Classic screens load from `public/`, its URL carries a version
([runtime.md](runtime.md#static-asset-delivery)). Admin custom CSS is linked after it as its own
`text/css` document ([`/cache/css/customizing.css`](../../app/Http/Controllers/CustomizingCssController.php),
OpenPNE 3 parity, with a version in its URL too) rather than inlined, so `@charset` / `@import` / relative `url(...)` keep
stylesheet semantics. `@vite` is not used for Classic.

The plugin stylesheets the skin leaves to each feature are vendored verbatim too, under the same
paths OpenPNE 3 served them from, so their relative `url(...)` resolves unchanged. They are linked
per page, not globally: [`PluginStylesheets`](../../app/Compat/PluginStylesheets.php) maps the
OpenPNE 3 module the route renders under ([`RouteParity::moduleFor()`](../../app/Compat/RouteParity.php))
to the module's `config/view.yml` `stylesheets` entry, and the shell links it between the skin and
the custom CSS. Global linking is not equivalent — each file also restyles shared kinds
(`.commentList`, `.recentList`), which OpenPNE 3 left untouched on other modules' screens. Plugin
images a template names directly are vendored the same way, and the byte lock in
[`PluginStylesheetsTest`](../../tests/Unit/Compat/PluginStylesheetsTest.php) covers both kinds.

Classic forms use the OpenPNE 3 `.form` two-column `<table>`; single-action confirmations and the
avatar upload stay free-form (no field table).

`#globalNav` and `#localNav` are OpenPNE 3's primary and secondary nav bars, both driven from the
admin-editable `navigations` table (`App\Services\NavigationService`); navigation settings are
Classic-only, since Modern's nav is component-driven. Two things keep a site's custom CSS matching
after the upgrade: the `group` type is emitted as OpenPNE 3's `community` word in the `<ul class>`
and the `<li>` id prefix (`Navigation::presentationToken`), and the `<li>` id is built from
`source_uri`, the original OpenPNE 3 value, while the upgrade normalizes `uri`. Which `#localNav`
set a page renders follows the community or subject a controller records
(`Controller::markLocalNavGroup` / `markLocalNavSubject`, OpenPNE 3's `sf_nav_type` / `sf_nav_id`),
community winning as its module's `default_nav` does. The renderer hides an item whose path matches
no route or an OpenPNE 3 compatibility shim, and draws a logout-style item (GET-unreachable in
OpenPNE 4) as a POST form button.

`#notificationCenter` sits between the logo and `#globalNav`, for a signed-in member only: the
vendored `NOTIFY_CENTER.png` sprite with three badges over its glyphs. The sprite is **one**
control. OpenPNE 3 bound a single click to `.ncbutton` and opened
`#notificationCenterDetail` in place; the icons never navigated and the badges were never targets,
so splitting them into three links reads right and behaves wrong — which, for a surface whose only
audience already knows the original, costs more than an unfamiliar control would. `.ncbutton` is
therefore what it is in OpenPNE 3: the click hook, matched by no stylesheet here or there.

The trigger ships as an ordinary link to the feed and the rows as forms, so the control works before
[the script](../../public/js/classic-notification-center.js) does; the script opens the panel
instead, fetching the rows on first open as OpenPNE 3 did. The two inline `%friend%` decisions read
who they are about from the member's own notification row rather than from the request body, and
follow the request's own state, so marking the panel read never retracts a decision still owed.

The badges count every unread row the feed shows
([`NotificationCenterCounts`](../../app/Features/Notifications/NotificationCenterCounts.php)), so they
agree with the Modern bell; the panel lists only the newest 20, so it ends with a link to the feed,
where the rest and mark-all-read are. Deliberately not the layer-1 counts behind the home cautions:
opting a kind out of the web channel would leave a badge standing over rows the feed never gets, and the
third badge would re-count the first two.
The cautions keep asking layer 1 and the two are not reconciled — OpenPNE 3's diverged the same way.
The home cautions are OpenPNE 3's `information` parts customizations on `member/homeSuccess`,
[one set](../../resources/views/home/partials/caution-lines.blade.php) in the order OpenPNE 3 sorted the
customize attribute names into, at the end of the first information box on the page; a home without one
draws a box of its own.

`/friend/manage` is OpenPNE 3's screen: the member's own roster with the unlink column. The
pending-request queues — a page OpenPNE 3 never had — live on the OpenPNE 4-native
`/friend/requests`, so the OpenPNE 3 URL is never answered by an unfamiliar screen.

Carried gaps:

- The skin's one dead `url(./skin/default/img/marker.gif)` ref (already broken in OpenPNE 3) and its
  fixed 950px width are kept as-is, and, like the OpenPNE 3 PC layout, the shell declares no
  viewport meta, so a narrow screen scales the skin rather than overflowing it.
- OpenPNE 4 has no `#SmtSwitch` smartphone-view toggle: a phone client is served Modern
  ([feature-modules.md](feature-modules.md#surface-selection)) and the browser's desktop-site mode
  is the way back, or the site is `classic_only` and a phone gets the scaled skin like everyone.
- The notification center's badges count the feed's unread rows (above) rather than OpenPNE 3's
  20-item `member_config` event store and clamp at `99+`, and its panel answers a decision by
  replacing the buttons with the outcome rather than OpenPNE 3's hardcoded Japanese.
- The unread-`%diary%`-comment caution has nothing to port to (OpenPNE 4 tracks no per-entry
  comment read state).
- The group talk that replaced the OpenPNE 3 community timeline is reached from a link box on the
  Classic group home rather than drawn inline on it; the OpenPNE 3 timeline URLs land on the talk
  screen ([group-talk.md](group-talk.md#the-classic-screen)).

### Themes

Three of OpenPNE 3's `opSkinThemePlugin` themes are vendored under
[`public/opSkinThemePlugin/`](../../public/opSkinThemePlugin). Any other package is brought in by
copying its directory ([upgrading-from-openpne3.md](../upgrading-from-openpne3.md), "Bringing an
OpenPNE 3 theme"): a theme is a directory whose `css/main.css` opens with the comment header the
plugin read, found on the filesystem by [`ClassicThemes`](../../app/Support/ClassicThemes.php) as
`opThemeAssetSearcher` found them. The `classic_theme` setting names the directory; it is a path
segment, so a name outside `[A-Za-z0-9_-]` or not on disk reads as the default skin. With a theme
chosen, the default skin is not linked and the package's `css/*.css` are linked in name order
**after** the module and custom CSS, which is where OpenPNE 3 placed them: the theme overrides both
(its `customizing.css` also preceded the module stylesheet, which is not reproduced).

The theme plugin also overrode the shell's templates, and with a theme chosen the shell follows them:
`#Header` becomes a `navbar` holding the local nav and the global nav as one dropdown, and
`x-classic.parts` writes `.well` where `.parts` was, while the frames marked `hand-written` keep
`.parts`: those OpenPNE 3 itself wrote as literal markup, plus the OpenPNE 4-only pages
(`timeline/index`, `timeline/tag`, the group talk box) drawn in their image. The themes' own
JavaScript (jQuery-bound) is not loaded, and the vendored packages leave it out; the `#license` span
a package's script may have filled stays empty.
[`classic-theme-nav.js`](../../public/js/classic-theme-nav.js) toggles the dropdown instead, and a
`noscript` rule leaves the menu open, where OpenPNE 3's stayed shut, since Settings, Invite and Log
out live only there. The `cerulean*` packages' `bootstrap.css` imports a font from
fonts.googleapis.com, so choosing one makes every Classic visitor's browser fetch from that host (the
Theme page says so).

### Error screens

403 / 404 / 419 render OpenPNE 3's `default/error` screen inside the shell —
[`ClassicErrorPage`](../../app/Support/ClassicErrorPage.php), wired as an exception render
callback rather than as `resources/views/errors/*.blade.php` overrides because the choice is
per-request: JSON clients, the admin realm and Modern keep the pages outside the shell, as does
every 5xx on all surfaces. Its body id is the one literal one: no route resolves here, so the parity
has nothing to derive it from. An unmatched URL arrives via `Route::fallback()` rather than the
router's own 404, which fires ahead of the `web` group and so carries no session, locale or response
headers; the fallback is GET-only, so an unrouted non-GET request answers 405.

## JavaScript compatibility

Legacy OpenPNE 3 JavaScript is Classic-only and ported only where a real
customization depends on it. Modern never loads legacy jQuery / `tiny_mce` and
similar. Classic loads jQuery for administrator HTML, behind
`OPENPNE_OPERATOR_JQUERY` ([security](security.md#administrator-content)).
Classic does not aim for unconditional byte-for-byte JS reproduction: if the
HTML/CSS hooks are present and a server-rendered or lightweight alternative
keeps existing customizations working, the difference is acceptable and recorded
as a gap.

Where Classic does ship a script of its own it follows one rule: every control is a working link or
form first, the script keeps the reader on the page but takes only a plain click (a modified or
non-primary one stays the browser's, as on Modern), lists arrive as HTML fragments and mutations
answer JSON, and a fragment carries no script. Who reacted is the exception
([reactions](reactions.md#classic)). The timeline's contracts are in
[timeline](timeline.md#classic-inline-replies).

A form of the app that posts a page posts once per press:
[`classic-submit-once.js`](../../public/js/classic-submit-once.js), loaded by the layout, swallows a
second press of the same button for a few seconds, or until the member changes a field. A form in an
administrator's HTML carries no `_token` and is left alone, and the script disables and marks nothing.

## Design-customization compatibility

OpenPNE 3 admin design customizations are reproduced in Classic as far as
possible: active skin/theme, custom CSS, PC HTML insertion slots, footer HTML,
banners, gadgets, layout and navigation settings.

Custom CSS, the PC HTML insertion slots and the footer are stored in `sns_settings` (the `Design`
[`SnsSettingKey`](../../app/Support/SnsSettingKey.php) group) and carried over verbatim by
[`SnsSettingUpgrade`](../../app/Upgrade/Steps/SnsSettingUpgrade.php) — stored without trimming so a
stylesheet's leading `@charset` survives. The inserts, the footer, a banner's custom content and the
`informationBox` / `freeArea` bodies are printed as Markdown unless the host allows raw HTML
([security.md](security.md#administrator-content)); the imported HTML stays stored beside its
Markdown version ([upgrade.md](upgrade.md#operator-html)). None of these, nor a banner or gadget, is
drawn on the registration screen of an address invited as administrator
([administrators.md](administrators.md#the-registration-screen)). HTML a package draws into the
shell, which the operator cannot edit, is a layout hook instead ([layout-hooks.md](layout-hooks.md)).

A banner (OpenPNE 3 `op_banner`) shows the administrator's own content or one of a pool of images at
random, by login state. Its images are served publicly through
[`BannerImageController`](../../app/Http/Controllers/BannerImageController.php): banners show to
guests, so unlike other files they are not auth-gated.

A link target an administrator typed outside those content fields — a banner image's URL, a
`linkListBox` row's — is drawn as a link only when [`OperatorLink`](../../app/Support/OperatorLink.php)
accepts it, and the two admin forms accept nothing else; any other value, which the upgrade still
carries over, shows the image or the text without a link.

Modern does not apply the same CSS/HTML. It offers its own settings: the logos (Classic's is set on
the Theme page), the header image,
the login-screen message, which Classic instead carries in its login gadgets, and the home notice,
which Classic carries in the home's `informationBox` gadgets; the Gadgets list names where the Modern
two are edited. In raw mode it also takes its own `<head>` and body-end HTML
([security.md](security.md), "Administrator content"), apart from Classic's because Modern runs it
once per full page load, not on every page. The login message is Markdown through the member-body sanitizer
([`MarkdownText`](../../app/Support/MarkdownText.php)), not an operator-HTML seam. Some settings
reach both surfaces — the SNS name, terms, navigation labels and policy URLs, and on the
[`BrandingSettings`](../../app/Filament/Pages/BrandingSettings.php) page the site icon and the brand
color, which the generated icon and the web manifest read ([site-icon.md](site-icon.md)). The admin
UI MUST label which
surface a setting affects, so an operator is never misled that a Classic-only custom CSS applies to
Modern — except on a single-surface install (`modern_only`, `classic_only`), where helper copy must
not mention surfaces at all (the *Appearance (Classic)* group name is the one fixed anchor, since the
upgrade guide and the upgrade runner's messages point at it). There the other surface's screens are hidden
([`ClassicAppearance`](../../app/Admin/ClassicAppearance.php), or for a Filament page
[`HiddenWhenModernOnly`](../../app/Filament/Concerns/HiddenWhenModernOnly.php);
[`HiddenWhenClassicOnly`](../../app/Filament/Concerns/HiddenWhenClassicOnly.php)), each page hides
its own sections and switches for the other surface, and a hidden stored value is neither shown nor
rewritten.

The Classic-only settings never reach a phone client, which is served Modern whatever the member
chose ([feature-modules.md](feature-modules.md#surface-selection)), as in OpenPNE 3, whose
smartphone layout carried none of the PC skin's customization. A `classic_only` site is the
exception: its phones get the PC layout, customization included. A migrated site's phone visitors
therefore see its Modern-only settings, defaults included; the Modern settings' helper texts say so,
and every screen the Appearance (Classic) menu opens says in its subheading that phones get Modern
instead (the note of `ClassicAppearance`, or
[`PhoneSurfaceSubheading`](../../app/Filament/Concerns/PhoneSurfaceSubheading.php)), so a
`classic_default` operator meets it in-product from either side.

## Compatibility levels

Classic compatibility is judged per item, not as uniform "exact reproduction"
([`CompatLevel`](../../app/Compat/CompatLevel.php)).

- **Level 1 — Must preserve.** Directly affects whether migration succeeds: an
  OpenPNE 3 URL resolving as canonical or compatibility URL; redirect/parity record
  for any moved canonical URL; primary flows (login, registration, password reset,
  withdrawal); existing-content view URLs; the layout/id/class a theme's CSS
  depends on; configured custom CSS / HTML insertion / banner / gadget; URLs in
  mail and notifications. A Level 1 item MUST be detectable by an invariant test, the
  route parity, or a customization smoke check.
- **Level 2 — Should preserve.** Existing customizations may break: fine-grained
  `parts` structure, pager/list/form class names, plugin CSS loading,
  page-specific body ids. Not preserving one is recorded as a gap with its reason
  and impact.
- **Level 3 — May differ.** Acceptable when functionally equivalent: internal
  controller structure, exact validation wording, JS implementation, minor HTML
  nesting. **OpenPNE 3 form field names are not preserved.** OpenPNE 4 introduces
  fields with no OpenPNE 3 counterpart, so matching the old field names would require per-form
  input translation, while the hooks most likely to affect existing customizations are ids,
  classes, layout structure, URLs, and configured HTML/CSS. The OpenPNE 3 core and the bundled
  plugins checked during this port do not key JS/CSS off field *names*; a theme, a plugin from
  another version, or an admin-panel customization still could, and such a case is treated as a
  Level 2 gap if it surfaces. The `#diary_body` *id* is preserved on the field.

Record a Level 2/3 gap with a short reason in the feature's parity or gap notes. A
gap promotes to Level 2 if a real theme or customization is found to depend on it.

## Audit

Classic compatibility is not eyeballed. Two machine-checked axes exist. The **route parity**:
`php artisan openpne:route-parity` renders the OpenPNE 3 ↔ Laravel route mapping from the typed
[`App\Compat\Parities`](../../app/Compat/Parities) classes, which the test suite binds to the
real routes (a renamed/removed route fails CI) and to the OpenPNE 3 route inventory (an un-ported
route surfaces rather than being silently dropped). The **screen parity**: `php artisan
openpne:screen-parity` renders, per Classic screen, the surface elements its inventory names —
fields, links, widgets and behaviors of the OpenPNE 3 template — with a port status from the same
classes' `screens()`; anything short of a faithful port must record why. Every GET route that
renders a Classic screen must carry an inventory — the audit test enumerates them and exempts
OpenPNE 4-native screens by name — but an inventory's element list is as complete as its author made
it, not a guarantee that nothing else is on the template.

Red flags for review: Modern code importing/including `dparts`, `LayoutA`–`LayoutE`, or opSkin
hooks; business logic or side effects written directly in a Classic or Modern controller instead of
the shared Action/Query.
