# Admin navigation

The admin sidebar is the way back to the site, the Dashboard and three groups, put together by
[`AdminApp`](../../app/Admin/AdminApp.php).

| Group | Holds |
|-------|-------|
| *(blank, first)* | The way back to the site, a link rather than a screen |
| *(ungrouped)* | [`Dashboard`](../../app/Admin/Dashboard/Dashboard.php), at the panel's own address |
| Members | The people on the site, and how they get in |
| Content | What members posted, for moderation |
| Site administration | Running the site: the way to its settings, the operation history, the caches, the report for an AI |

What an operator configures is not in the sidebar, whose rows would double: the one row *Settings* leads to the page of the settings
([`SettingsIndex`](../../app/Admin/SettingsIndex.php)), which lists their screens by topic and says under each what it holds. The row is
marked on every one of those screens, and each has a link back to that page.

| Topic | Holds |
|-------|-------|
| Registration and members | Who joins, what they are asked and what they show |
| Whole site | The site itself, its look, its texts, words and mails |
| Features | The feature switches, then each feature's own settings |
| Appearance (Classic) | Classic-surface look and layout |
| Other settings | A site's own screens that name no topic (`__('Settings')`); not there without one |

The screens are listed in `AdminApp::SCREENS` and drawn by an Inertia app of their own
([`admin.tsx`](../../resources/js/admin.tsx)), apart from the member pages'. A link from the panel to
anything that is not one of its screens, the member pages included, loads the page in full;
`LoadAdminRealmInFull` sees to it for a redirect.

Each is an [`App\Admin\Screen`](../../app/Admin/Screen.php) of one of three kinds: a
[`SettingsScreen`](../../app/Admin/Settings/SettingsScreen.php) for the settings of a group (or a [`FormScreen`](../../app/Admin/Settings/FormScreen.php) with a page of its own), an
[`AdminList`](../../app/Admin/Lists/AdminList.php) on a screen of its own for what grows with the site, and an
[`ItemsScreen`](../../app/Admin/Items/ItemsScreen.php) for the few things an operator sets up one by one
(profile items, reactions, gadgets, banner images). Every settings screen shares one controller, as does every items screen, and so the operation history.

## Naming

- **Members / Content** entries are plain entity nouns — what the screen lists (`Diaries`,
  `Files`). Term-configurable nouns go through `%term%` placeholders (see [i18n](i18n.md)).
- **Settings** entries read `<Subject> settings` (`Site look settings`, `%Diary% settings`; ending in
  `設定` in Japanese), so an entry says what it configures without needing its topic for context. Those of Appearance (Classic)
  are named as OpenPNE 3 names them.
- **What the page of the settings says under an entry** are the names of the settings inside, from `places()`. A screen whose
  names say little by themselves gives a few words in `holds()` instead, as a list of items does.
- **No two entries may render the same label**, in either locale. This follows from the two rules
  above rather than standing on its own: one subject named twice means two screens claim one job.
- **What a button or a form calls one of the things** ("Create Gadget") is the plain name of the thing, a
  different job from labelling a sidebar row.

## Placement

Every screen but the dashboard declares its group, or for one of settings its topic, and an explicit `$navigationSort`, unique within
it, and each of them holds at least one entry of the release's own (Other settings aside).

[`AdminNavigationConventionsTest`](../../tests/Feature/Admin/AdminNavigationConventionsTest.php)
enforces the group, sort and label rules over those screens. It builds its set from
`AdminApp::SCREENS`, deliberately not from the sidebar, which holds only what the current request may see: `InviteMembers` hides itself on a closed registration mode
and the Appearance screens hide themselves on `modern_only` (the Modern-only screens on
`classic_only`), so a request-derived set would let exactly those screens drift.

A composer package, or a site with screens of its own, may add screens
and rows ([below](#a-screen-of-the-sites-own)). Those are
theirs to place and label; the three groups keep their relative order around them.

## Adding to the navigation

- **Prefer an existing screen.** A new operator-facing option is first a key in
  [`SnsSettingKey`](../../app/Support/SnsSettingKey.php) under an existing
  [`SettingGroup`](../../app/Support/SettingGroup.php), rendered by the page that already owns that
  group. On a [`SettingsScreen`](../../app/Admin/Settings/SettingsScreen.php) that is one
  `SettingField` in its `sections()`; the save, the check of the value and the operation history
  follow from it. A save sends only the settings changed on the page, and text is stored as it was typed. A new screen is the second choice — a list that grows an entry per feature stops
  being scannable, and the cost lands on every operator, not just the one using the new feature.
- **One home per screen.** A screen appears once, in the sidebar or on the page of the settings. Other ways to reach it are
  links inside the pages that need them, never a second entry. A new link of this
  kind goes in the screen's `links()`, which name each one
  as its home does and hide the link while the screen does not open (a registration mode
  without invites, a surface mode that hides it).

## A screen of the site's own

A site that builds its own frontend ([changing-the-source.md](../changing-the-source.md)) adds a screen as
the release's own are added. For records an administrator adds, edits, puts in order and deletes:

- A class that extends [`ItemsScreen`](../../app/Admin/Items/ItemsScreen.php), in the site's own directory:
  the model, the group, label and sort of its row, what a row of the list shows, and the values, rules and save of
  its form. The model's table needs an integer `sort_order`; a
  boolean `is_enabled`, cast as one and given as the row's `enabled`, puts a switch in the list. `App\Site\SiteLinks` answers at `/admin/site-links`.
- A line for it in `AdminApp::ITEMS`. The routes, the list, its order, the deletes and the operation history
  follow from that.
- The form, a React component on `useItemForm` and `ItemForm`, and a line for it in the `pages` of
  [`admin.tsx`](../../resources/js/admin.tsx) under the name `formPage()` gives.

`tests/modified-site/adapt.patch` is such a screen, whole; the class `App\Site\SiteLinks` is in it, not in a release. For the others:

- **A form of settings that are not `SnsSettingKey`s**, kept in the site's own table: a class that extends
  [`FormScreen`](../../app/Admin/Settings/FormScreen.php), listed in `AdminApp::SETTINGS`. Its `toProps()` gives the
  `sections` that `settings.tsx` draws, as [`SettingsScreen`](../../app/Admin/Settings/SettingsScreen.php) does, so it needs no page.
- **A long list to search, sort and filter**: the query, searches, orders, filters and row in a class that extends
  [`AdminList`](../../app/Admin/Lists/AdminList.php), drawn by `DataList`, with `ItemForm` where a row is edited.
  On a phone the filters and the order fold behind one button; those in use stay listed under it, each with a way to clear it.
  [`GroupListScreen`](../../app/Admin/Groups/GroupListScreen.php), `GroupsController`, `groups.tsx` and `group-form.tsx` are one, whole.
- **Anything else** extends [`Screen`](../../app/Admin/Screen.php).

The last two are listed in `AdminApp::SCREENS`, and have routes of their own beside the panel's in
`routes/web.php`, in the group no browser keeps (`NoStore:recorded`), and a page in `admin.tsx`.

## A page of a package or of the site's own

A composer package has no say in the frontend's build, so its page is one it draws itself, with Blade or
anything else, and [`AdminRows`](../../app/Admin/AdminRows.php) gives it a row of the sidebar. From the
package's service provider:

```php
app(AdminRows::class)->add(fn (): array => [
    'group' => __('Site administration'),
    'label' => 'My report',
    'url' => url('/admin/my-report'),
]);
```

The group is the heading as it reads. One that is not among the three stands after them, or, with
`'ahead' => true` on any of its rows, between the Dashboard and the three. A row for `__('Settings')`, `__('Appearance (Classic)')`
or `__('System')`, groups the sidebar had up to 4.0.0-alpha.6, stands in Site administration. `'group' => null` puts the row right
under the Dashboard, with no heading. `'badge' => 3` shows how many things wait on that page, as the panel's
own rows do; 0 shows nothing. A closure that returns null leaves the row out. It is read again for every page
of the panel, so a count in it has to be a quick one.

The page's route goes under `/admin` in the `web` group, where the panel's gate asks for the administrator;
outside either, the package has to ask itself. The sidebar opens the page with a full load.

The panel draws no frame around such a page. One that draws a header like the panel's can use the same choices:

- **Log out**: a form that posts to `/admin/logout`, with the CSRF token.
- **Language**: a post of `locale` (`ja` or `en`), with the CSRF token, to `/admin/locale/session`. It answers 204, so the page then
  loads itself again. Under `/admin`, `app()->getLocale()` is the panel's language.
- **Light or dark**: `light`, `dark` or `system` in `localStorage`, under `filament:theme:mode`; nothing there is `system`. The
  name is from the time before 4.0.0-alpha.6: browsers keep an administrator's choice under it.

A change to these is told in [upgrade-notes.md](../upgrade-notes.md) at the release, so say it in the pull request. The rest of the panel's page is its own and changes with no such note: the
names of the CSS variables and classes, the elements, the files of `public/build` and the props of its pages, `navigation` among them.
Rows are added and placed with `AdminRows` alone.

## Settings order

The topics run from who joins to single features and then to Classic, and the entries of each from the
general to the particular.
[`AdminNavigationConventionsTest`](../../tests/Feature/Admin/AdminNavigationConventionsTest.php)
pins the order, so a new settings screen fails it until it is given a place.

- **Place a new entry beside the entries it relates to**, not at the end because the end is free.
- **Move or rename an existing entry only for a concrete gain to operators.** Every move costs each
  operator who learned where the entry was.

## Page chrome

- **No section heading repeats the page title.** A single-section page leaves the section unheaded;
  a heading earns its place only by naming a subgroup within the page (`Custom CSS`, `Footer`).
- **No breadcrumbs.** The sidebar marks where the reader is, a screen of settings has a link back to the page of them, and a form one back to its list.
- **The box over the sidebar finds screens and the settings inside them**, by their names, by the texts under them
  and by other words for them ([`Finder`](../../app/Admin/Finder.php)). What members made is not in it: it leads to the lists that search that.
  A screen says what it holds in `places()`, which a form of settings has from its fields, and its other words stand in
  `lang/*/finder.php`. A place's address ends in `#` and the `id` of its part of the page, which takes the class `foundPlace`.
- **A page asks before unsaved changes are lost**, through `useUnsavedGuard`, as the member pages do.
- **A form of settings ends in a [`SaveBar`](../../resources/js/admin/components/save-bar.tsx)**, which stays in view and
  says so while something is unsaved. A switch looks as though it had taken effect, and the save may be screens below it.
- **An operation on a row keeps the list where it was** (`preserveScroll: true`). The layout then keeps the message of
  what came of it in view under the header, since the top of the page may not be. A saved form starts from its top.
- **What is pinned to an edge of the window takes [`useScrollPadding`](../../resources/js/admin/use-scroll-padding.ts)**, so that
  neither a focused control nor the line being written ends up behind it.
