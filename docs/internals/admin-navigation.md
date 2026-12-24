# Admin navigation

The admin sidebar is the way back to the site, the Dashboard and five groups, registered in
[`AdminPanelProvider`](../../app/Providers/Filament/AdminPanelProvider.php).

| Group | Holds |
|-------|-------|
| *(blank, first)* | The way back to the site, a panel navigation item rather than a screen |
| *(ungrouped)* | [`Dashboard`](../../app/Admin/Dashboard/Dashboard.php), at the panel's own address |
| Members | The people on the site, and how they get in |
| Content | What members posted, for moderation |
| Settings | What an operator configures |
| Appearance (Classic) | Classic-surface look and layout |
| System | Running the install itself |

Most screens are Filament pages and resources in `app/Filament`. The screens listed in
[`AdminApp`](../../app/Admin/AdminApp.php) are drawn by an Inertia app of their own
([`admin.tsx`](../../resources/js/admin.tsx)), at the addresses their Filament pages had. The panel's
sidebar is the one list of both: `AdminApp` adds its rows there and reads the whole back for its own
sidebar, so a package's screens stand in either. A link from one kind to the other loads the page in
full; `LoadAdminRealmInFull` sees to it for a redirect.

Each is an [`App\Admin\Screen`](../../app/Admin/Screen.php) of one of three kinds: a
[`SettingsScreen`](../../app/Admin/Settings/SettingsScreen.php) for the settings of a group (or a [`FormScreen`](../../app/Admin/Settings/FormScreen.php) with a page of its own), an
[`AdminList`](../../app/Admin/Lists/AdminList.php) on a screen of its own for what grows with the site, and an
[`ItemsScreen`](../../app/Admin/Items/ItemsScreen.php) for the few things an operator sets up one by one
(profile items, reactions, gadgets, banner images). Every settings screen shares one controller, as does every items screen, and so the operation history.

## Naming

- **Members / Content** entries are plain entity nouns — what the screen lists (`Diaries`,
  `Files`). Term-configurable nouns go through `%term%` placeholders (see [i18n](i18n.md)).
- **Settings** entries read `<Subject> settings` (`Logo & color settings`, `%Diary% settings`; ending in
  `設定` in Japanese), so an entry says what it configures without needing its group for context.
- **No two entries may render the same label**, in either locale. This follows from the two rules
  above rather than standing on its own: one subject named twice means two screens claim one job.
- A Resource overrides `getNavigationLabel()` for this, never its `modelLabel` /
  `pluralModelLabel` — those stay the plain entity name that buttons, breadcrumbs and record
  headings read ("Create Gadget"), which is a different job from labelling a sidebar row.

## Placement

Every entry of `App\Filament` and `App\Admin` but the dashboard declares its group and an explicit `$navigationSort`, unique within its
group, and each of the five groups holds at least one entry. An omitted sort falls back to discovery
order, which tracks the filesystem rather than any intent.

[`AdminNavigationConventionsTest`](../../tests/Feature/Filament/AdminNavigationConventionsTest.php)
enforces the group, sort and label rules over those screens. It builds its set from `AdminApp` and
the pages and resources the panel registers — deliberately not from `getNavigation()`, which returns
only what the current request may see: `InviteMembers` hides itself on a closed registration mode
and the Appearance screens hide themselves on `modern_only` (the Modern-only screens on
`classic_only`), so a request-derived set would let exactly those screens drift.

A composer package may add its own groups and screens to the panel through `Panel::configureUsing()`.
Those are the package's to place and label; the five groups keep their relative order around them.

## Adding to the navigation

- **Prefer an existing screen.** A new operator-facing option is first a key in
  [`SnsSettingKey`](../../app/Support/SnsSettingKey.php) under an existing
  [`SettingGroup`](../../app/Support/SettingGroup.php), rendered by the page that already owns that
  group. On a [`SettingsScreen`](../../app/Admin/Settings/SettingsScreen.php) that is one
  `SettingField` in its `sections()`; the save, the check of the value and the operation history
  follow from it. A save sends only the settings changed on the page, and text is stored as it was typed. A new sidebar entry is the second choice — a sidebar that grows a row per feature stops
  being scannable, and the cost lands on every operator, not just the one using the new feature.
- **One home per screen.** A screen appears in the sidebar exactly once. Other ways to reach it are
  links inside the pages that need them, never a second entry. A new header or hint link of this
  kind is built by [`ScreenLink`](../../app/Filament/Support/ScreenLink.php), which names the screen
  as the sidebar does and hides the link while the screen does not open (a registration mode
  without invites, a surface mode that hides it).

## Settings order

The Settings group runs from the site as a whole to single features: the site itself, who joins and
what members show, the texts and words it speaks in, how it looks and opens, then the feature
switches and each feature's own settings.
[`AdminNavigationConventionsTest`](../../tests/Feature/Filament/AdminNavigationConventionsTest.php)
pins the order, so a new settings screen fails it until it is given a place.

- **Place a new entry beside the entries it relates to**, not at the end because the end is free.
- **Move or rename an existing entry only for a concrete gain to operators.** Every move costs each
  operator who learned where the entry was.

## Page chrome

- **No section heading repeats the page title.** A single-section page leaves the section unheaded;
  a heading earns its place only by naming a subgroup within the page (`Custom CSS`, `Footer`).
- **List pages carry no breadcrumbs** — at depth 1 the trail only self-links. The base
  [`ListPage`](../../app/Filament/Resources/Pages/ListPage.php) drops them; create, edit and view
  keep Filament's default trail.
- **No global search in the top bar.** Filament's global search finds the record titles of a few
  resources, never the settings screens, while a box above every page reads as searching the whole
  panel. Each list keeps its own table search.
- **A page asks before unsaved changes are lost**, through Filament's `unsavedChangesAlerts()`. A
  page with a form of its own uses `HasUnsavedDataChangesAlert` and calls `rememberData()` once it
  has saved; left out, the saved page would go on asking. The Inertia screens use `useUnsavedGuard`, as
  the member pages do.

[`AdminPageChromeTest`](../../tests/Feature/Filament/AdminPageChromeTest.php) enforces the first two,
[`AdminGlobalSearchTest`](../../tests/Feature/Filament/AdminGlobalSearchTest.php) the third,
[`AdminUnsavedChangesTest`](../../tests/Feature/Filament/AdminUnsavedChangesTest.php) the last.
