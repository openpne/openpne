# Feature toggles

An administrator can switch a **feature unit** off site-wide. OpenPNE 3 did this by disabling a
plugin (`plugin.is_enabled`) or, for friends, by `sns_config.enable_friend_link`; OpenPNE 4 keeps
the same semantics in one registry, the cases of [`App\Support\Feature`](../../app/Support/Feature.php).

## Storage

Each unit's flag is an `sns_settings` row, declared as a
[`SnsSettingKey`](../../app/Support/SnsSettingKey.php) in the `Features` group and switched on
[`FeatureSettings`](../../app/Filament/Pages/FeatureSettings.php).

**An absent row means enabled**, mirroring OpenPNE 3's lazy `plugin` rows: an install that never
opened the settings page runs every feature. Decoding is deliberately **fail-open** — only an explicit `'0'` disables — because
this is an availability switch: a malformed value must not black out a module and strand its
content. The security keys in the same enum fail *closed*, for the opposite reason.

## Dependencies

`groupTopic`, `groupEvent` and `groupTalk` live inside `group` (`Feature::parent()`).
`Feature::enabled()` is the unit's own flag **and** every ancestor's, so a call site asks for the
unit alone and does not restate the dependency.

## Enforcement

[`EnsureFeatureEnabled`](../../app/Http/Middleware/EnsureFeatureEnabled.php) answers 404 for a
disabled unit's routes, the answer OpenPNE 3 gave once a plugin's routes stopped existing. The
routes stay **registered** —
[`RouteParityAuditTest`](../../tests/Feature/Compat/RouteParityAuditTest.php) asserts every mapped
route exists — so the middleware, not the route table, is the gate.
[`FeatureRouteMiddlewarePinTest`](../../tests/Feature/Http/FeatureRouteMiddlewarePinTest.php) pins
where it is attached.

Deliberately **not** gated: the shared compose preview (its store path gates per feature), blocks,
member profiles, and the `/m/*` compat redirects (their canonical target answers).

## Classic surface

A 404 is the answer of last resort; the Classic screens stop offering the unit in the first place.
The navigation ([`NavigationService`](../../app/Services/NavigationService.php)) resolves each row's
target route and drops the row when that route carries the gate of a switched-off unit. The gadgets
do the same through [`GadgetKind::feature()`](../../app/Gadgets/GadgetKind.php).

## Modern surface

The Inertia shell shares `enabledFeatures` (`Feature::enabledMap()`), and the screens stop offering a
switched-off unit.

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
implements [`FeatureNotification`](../../app/Notifications/FeatureNotification.php).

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

## What a disabled unit does not change

Switching `friend` off does **not** collapse `Visibility::Friends`: existing friendships keep
deciding who may read friends-only content, so nothing a member published becomes more visible than
they chose. Existing Friends rows keep that read-time clearance — a direct read or permalink is
neither widened nor rewritten.

What the tier loses is its place in the **pickers** — every audience a *member selects*. No new
friendship can form, so a form composing new content — a diary, a timeline post, a profile value,
the age gate — stops offering Friends and the matching rule stops accepting it, both built from one
option list ([`VisibilityChoices`](../../app/Support/VisibilityChoices.php)). An edit form is the
exception: it keeps offering the audience its own row already carries, so saving an untouched form
re-posts Friends instead of clamping the row to Members — the same sticky current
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
Three seams state the dependency where the owning unit is a different one:
`FeatureRouteMiddlewarePinTest`'s dependency map (a route needing a second gate),
[`GadgetKind::dependsOn()`](../../app/Gadgets/GadgetKind.php) (a second unit per context) and
`NotificationKindDefinition::$dependsOn` (read by `NotificationKind::isAvailable()`, which the
settings and each fan-out consult).

## Upgrade

An upgraded site comes up with what OpenPNE 3 had switched off still switched off. Two sources feed
it: the `plugin` table (`opDiaryPlugin`, `opMessagePlugin`, `opTimelinePlugin`,
`opCommunityTopicPlugin`) and `sns_config.enable_friend_link`, carried by the
[`FeatureFlagUpgrade`](../../app/Upgrade/Steps/FeatureFlagUpgrade.php) steps.

**Only switched-off units are written.** Carrying the enabled rows as well would make the result
depend on whether OpenPNE 3 happened to write one; a site that never disabled anything migrates with
no feature row at all.

`opCommunityTopicPlugin` shipped the topic board and events together; OpenPNE 4 toggles them
separately, so that one source row becomes two rows through two steps
(`PluginFeatureUpgrade` + `GroupEventPluginFeatureUpgrade`). Groups themselves have no
source: OpenPNE 3 could not switch the container off, so nothing is written and it stays enabled
while its disabled children carry their own state over.

Several steps write `sns_settings`, and the runner stamps `surface_mode` into it after the walk,
so each step declares the rows it owns
([`UpgradeStep::targetFilter()`](../../app/Upgrade/UpgradeStep.php)) and
[verify](../../app/Upgrade/Verify/UpgradeVerifier.php) counts only those. A feature step owns its
own keys **at `'0'`**, which also keeps out of the count the enabled rows `FeatureSettings`
materializes for every unit on its first save — verify is the pre-switchover gate, so an operator
switching something off between the run and the check is outside its window.
