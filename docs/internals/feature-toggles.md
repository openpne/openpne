# Feature toggles

An administrator can switch a **feature unit** off site-wide. OpenPNE 3 did this by disabling a
plugin (`plugin.is_enabled`) or, for friends, by `sns_config.enable_friend_link`; OpenPNE 4 keeps
the same semantics in one registry, the cases of [`App\Support\Feature`](../../app/Support/Feature.php).

## Storage

Each unit's flag is an `sns_settings` row, declared as a
[`SnsSettingKey`](../../app/Support/SnsSettingKey.php) in the `Features` group and toggled on
[`FeatureSettings`](../../app/Filament/Pages/FeatureSettings.php).

**An absent row means enabled**, mirroring OpenPNE 3's lazy `plugin` rows. `uploadFile` is the
exception: it is off until an administrator or the upgrade switches it on, and only a stored `'1'`
reads as on, so a site that never offered member file links does not start doing so.

**A new site starts with `block` off**, by a stored `'0'`: `openpne:install` writes the row
([`NewSiteSettingsSeeder`](../../database/seeders/NewSiteSettingsSeeder.php)), as most small
communities have no use for blocking. The default stays on, so a site that was running before the unit
existed, or one upgraded from OpenPNE 3, whose members may hold blocks, keeps it without a row. The
upgrade is why the seeder is the place: it runs on a schema made by `migrate` alone, and a row left by
an install is removed with the rest by `--force-restart`.

## Enforcement

[`EnsureFeatureEnabled`](../../app/Http/Middleware/EnsureFeatureEnabled.php) answers 404 for a
disabled unit's routes, the answer OpenPNE 3 gave once a plugin's routes stopped existing. The
routes stay **registered** —
[`RouteParityAuditTest`](../../tests/Feature/Compat/RouteParityAuditTest.php) asserts every mapped
route exists — so the middleware, not the route table, is the gate.
[`FeatureRouteMiddlewarePinTest`](../../tests/Feature/Http/FeatureRouteMiddlewarePinTest.php) pins
where it is attached.

`reactions` owns no route: each surface's reaction routes carry its gate beside their owner's, and
the pin test requires it of every route whose name holds `.reactions.`. Off, it empties the chips and
the vocabulary a page is handed ([reactions.md](reactions.md#the-vocabulary)).

`stickers` gates the screen where a group's pictures are registered, beside `group` and `groupTalk`. Off,
the composers are not handed anything to offer, a look sent all the same is dropped and a picture refused,
while a message already sent keeps its own ([stickers.md](stickers.md)).

`polls` gates every `/polls/` route. Off, no form offers one and none is drawn, a post sent
with one all the same is refused, and those made before come back with the unit. The unit of the post a
poll is in is asked as well ([polls.md](polls.md)).

Deliberately **not** gated: the shared compose preview (its store path gates per feature),
member profiles, the block list and the lifting of a block
([below](#what-a-disabled-unit-does-not-change)), and the `/m/*` compat redirects (their canonical target answers).

OpenPNE 3's shared topic / event search URLs carry only the `group` gate: the board they search is a
query parameter, so the controller answers 404 for a disabled one, after the search limiter has
counted the request.

## Classic surface

A 404 is the answer of last resort; the Classic screens stop offering the unit in the first place.
The navigation ([`NavigationService`](../../app/Services/NavigationService.php)) and the gadgets
([`GadgetKind::feature()`](../../app/Gadgets/GadgetKind.php)) drop what a switched-off unit gates.

## Modern surface

The Inertia shell shares `enabledFeatures`, and the screens stop offering a switched-off unit.

**Those checks are presentation only.** A disabled unit's data never enters the Inertia payload:
the controllers and the cross-feature aggregate queries skip the work and hand the serializers
empty collections, so an emptied section and a genuinely empty one are indistinguishable in the
JSON — hiding a section in React would otherwise ship the rows it hides. A feature's own queries
carry no check (their routes already answer 404); the constraint sits in the aggregate that reaches
across units — [`JoinedGroupActivity`](../../app/Features/Home/Queries/JoinedGroupActivity.php)
holds its own ([feature-modules.md](feature-modules.md#authorization-and-visibility)), the dashboard and profile
adapters hold the rest.

## Notifications

A switched-off unit sends nothing and shows nothing, and its stored rows are left alone.

**The send gate is `shouldSend()`**, contributed by
[`GatedByFeature`](../../app/Notifications/Concerns/GatedByFeature.php) to every notification that
implements [`FeatureNotification`](../../app/Notifications/FeatureNotification.php). A class that also
implements [`RequiresFeatures`](../../app/Notifications/RequiresFeatures.php) needs every unit it names
on as well, at sending and in the display filter alike.

**The display filter is the `type` column** — the class each row was written by — applied by
[`VisibleNotifications`](../../app/Features/Notifications/Queries/VisibleNotifications.php) to the
feed, the header center's window and the unread badge count. Not the payload's `kind`: that is a
nullable JSON path, where a row missing the key falls out of both sides of a comparison and
disappears silently.

Mark-all-read runs through the same filter, so **a hidden row stays unread** and returns exactly as
the member left it.

## File delivery

[`FilePolicy`](../../app/Policies/FilePolicy.php) refuses a switched-off unit's bytes — otherwise a
diary's images would still render while the diary itself answers 404
([feature-modules.md](feature-modules.md#authorization-and-visibility)).

The refusal is the application's. A variant URL already signed for a member, on a page drawn while the
unit was on, is still answered ahead of the framework while that member's browser sends the image
cookie it was signed for ([images.md](images.md), "The fast path").

The admin file monitor reads through its own route (`AdminFileController`, the administrator gate, no policy),
so an operator keeps moderating a unit they switched off.

`uploadFile` closes only its page. Its files are member-owned, outside the unit, and keep answering
at the URLs pasted into posts, which switching the page off must not break.

## What a disabled unit does not change

Switching `block` off stops **new** blocks only. The ones already made keep deciding who sees whom,
since dropping them would show a member to the person they hid from, without either having acted. So
no visibility rule in [`BlockLookup`](../../app/Features/Block/BlockLookup.php) asks the switch, and
`block.list` and `block.remove.*` answer while the unit is off: a member can always see and lift their
own. The settings lead there only while the unit is on or the member has a block (`listOfferedTo()`),
and both screens say that a lifted block cannot be put back.

Switching `friend` off does **not** collapse `Visibility::Friends`: existing friendships keep
deciding who may read friends-only content, so nothing a member published becomes more visible than
they chose. Existing Friends rows keep that read-time clearance — a direct read or permalink is
neither widened nor rewritten.

What the tier loses is its place in the **pickers** — every audience a *member selects*. No new
friendship can form, so a form composing new content — a diary, a timeline post, a profile value,
the age gate — stops offering Friends and the matching rule stops accepting it
([`VisibilityChoices`](../../app/Support/VisibilityChoices.php)). An edit form keeps a stored
Friends — the same sticky current
[`EditProfileFields`](../../app/Features/Profile/Queries/EditProfileFields.php) and
`AgeVisibility::defaultFor()` hold for a stored value, since the profile form re-posts every audience
on every save. Where nothing is stored yet the pre-selection clamps to Members **visibly** — the
registration form's admin default, the member's diary compose default — because the member reads that
select before submitting, and the stored preference row is left as they set it.

A non-editable profile field (`is_edit_public_flag` off) is a deliberate exception: its audience is
the **administrator's forced policy**, not a member pick — no select renders and the row stores null,
read as the field's `default_visibility`. A forced default of Friends therefore stays effective while
the unit is off; reinterpreting it as Members would itself widen an audience nobody chose. The picker
doctrine governs member-selectable audiences only.

What does go is the **friend lenses other features own**, because a lens's purpose *is* the unit.
These seams state the dependency declaratively where the owning unit is a different one:
`FeatureRouteMiddlewarePinTest`'s dependency map (a route needing a second gate),
[`GadgetKind::dependsOn()`](../../app/Gadgets/GadgetKind.php) (a second unit per context) and
`NotificationKindDefinition::$dependsOn` (read by `NotificationKind::isAvailable()`, which the
settings and each fan-out consult).

## Upgrade

An upgraded site comes up with what OpenPNE 3 had switched off still switched off. For the units on
by default, two sources feed it: the `plugin` table (`opDiaryPlugin`, `opMessagePlugin`,
`opTimelinePlugin`, `opCommunityTopicPlugin`, `opLikePlugin`) and `sns_config.enable_friend_link`,
carried by the [`FeatureFlagUpgrade`](../../app/Upgrade/Steps/FeatureFlagUpgrade.php) steps, which
write only switched-off units: carrying the enabled rows as well would make the result depend on
whether OpenPNE 3 happened to write one.

`opTimelinePlugin` is written only where the site showed no activity of its own: OpenPNE 3's core had
an activity box and pages that ran without the plugin, so a disabled plugin leaves the timeline on
where an activity box is placed in any context or a navigation entry leads to an activity page
([`CoreActivity`](../../app/Upgrade/Steps/CoreActivity.php)). The plugin's own boxes are then left
behind, as OpenPNE 3 did not draw them.

`uploadFile` is the reverse, being off by default:
[`UploadFileFeatureUpgrade`](../../app/Upgrade/Steps/UploadFileFeatureUpgrade.php) writes `'1'`
where the site's side banner held opUploadFilePlugin's `fMenu` gadget and no `plugin` row switched
the plugin off. The gadget is the operator's choice to show the box; whether the plugin was on disk
is not in the database. It owns its key at `'1'`.

`opCommunityTopicPlugin` shipped the topic board and events together; OpenPNE 4 toggles them
separately, so that one source row becomes two rows through two steps
(`PluginFeatureUpgrade` + `GroupEventPluginFeatureUpgrade`). Groups themselves have no
source: OpenPNE 3 could not switch the container off, so nothing is written and it stays enabled
while its disabled children carry their own state over. Blocks have none either, and stay enabled.

Several steps write `sns_settings`, and the runner stamps `surface_mode` into it after the walk,
so each step declares the rows it owns
([`UpgradeStep::targetFilter()`](../../app/Upgrade/UpgradeStep.php)) and
[verify](../../app/Upgrade/Verify/UpgradeVerifier.php) counts only those. A feature step owns its
own keys at the value it writes (`'0'`, or `'1'` for `uploadFile`), which also keeps out of the
count the rows `FeatureSettings` materializes for every unit on its first save — verify is the
pre-switchover gate, so an operator switching a unit either way between the run and the check is
outside its window.
