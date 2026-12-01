# Feature toggles

An administrator can switch a **feature unit** off site-wide. OpenPNE 3 did this by disabling a
plugin (`plugin.is_enabled`) or, for friends, by `sns_config.enable_friend_link`; OpenPNE 4 keeps
the same semantics in one registry.

The nine units are the cases of [`App\Support\Feature`](../../app/Support/Feature.php):
`diary`, `directMessage`, `timeline`, `group`, `groupTopic`, `groupEvent`, `groupTalk`, `friend`,
`mcp`. The case value is the feature vocabulary the
[surface resolver](feature-modules.md#surface-selection) already uses, and normally the route-name
prefix and the URL segment too. Some units come apart from it: `group`'s URL segment is `groups`,
`directMessage`'s routes and URLs stay
on the OpenPNE 3 `message` word until they are redesigned, and `groupTopic` / `groupEvent` /
`groupTalk` own `group.topics.*` / `group.events.*` / `group.talk.*` — nested inside their parent's
prefix, which `owningRouteName()` resolves by longest match. They declare their prefixes explicitly
instead of deriving them. `mcp` declares the OAuth sign-in routes (`passport.`, `mcp.oauth.`); the
`/mcp` routes themselves come from the package unnamed, and the gate audit claims them by URL
segment ([mcp.md](mcp.md)).

**Switching a unit off is a gate, not a data operation.** Diaries, messages, topics, files and
friendships stay exactly as they were, and switching the unit back on restores the feature intact.
Nothing is deleted, anonymized or rewritten.

## Storage

Each unit's flag is an `sns_settings` row, declared as a
[`SnsSettingKey`](../../app/Support/SnsSettingKey.php) in the `Features` group
(`feature_diary_enabled`, …) and read through
[`SnsSettingService`](../../app/Services/SnsSettingService.php)'s core cache tier, so the gate costs
no extra query per request. The DB row is authoritative; this is **not** the dormant
`config/features.php` / `modern_status` seam, which answers a different question (which surface
renders a feature, see [feature-modules.md](feature-modules.md#surface-selection)) and stays unused.

**An absent row means enabled**, mirroring OpenPNE 3's lazy `plugin` rows: an install that never
opened the settings page runs every feature, and the upgrade writes a row only for a unit OpenPNE 3
had switched off. Decoding is deliberately **fail-open** — only an explicit `'0'` disables — because
this is an availability switch: a malformed value must not black out a module and strand its
content. The security keys in the same enum fail *closed*, for the opposite reason.

## Administration

[`FeatureSettings`](../../app/Filament/Pages/FeatureSettings.php) (admin → Settings → Feature settings)
carries one toggle per unit and, like its sibling settings pages, stores every key of its group on
save — so the first save materializes a row for every unit, including the enabled ones. Only the
settings cache is cleared; the nav and gadget row caches never embed feature state (see below).

## Dependencies

`groupTopic`, `groupEvent` and `groupTalk` live inside `group`
(`Feature::parent()`). `Feature::enabled()` is the unit's own flag **and** every ancestor's, so
switching groups off takes the topic board, events and talk with it whatever their own rows say. The
dependency is resolved in the registry, never re-stated at a call site.

## Enforcement

[`EnsureFeatureEnabled`](../../app/Http/Middleware/EnsureFeatureEnabled.php) answers 404 for a
disabled unit's routes, the answer OpenPNE 3 gave once a plugin's routes stopped existing. The
routes stay **registered** —
[`RouteParityAuditTest`](../../tests/Feature/Compat/RouteParityAuditTest.php) asserts every mapped
route exists — so the middleware, not the route table, is the gate. It is attached in
[`routes/web.php`](../../routes/web.php): to each unit's route group, and individually to the
feature-owned endpoints that live outside their prefix (e.g. `member.config.diary`,
`notifications.center.friendAccept` / `friendReject`), to the `group` seat an owner gives an AI
account from the member-config pages (`member.config.ai.groups.*`, routes no unit owns), and to the
`mcp` OAuth consent screen. The rest of `mcp` carries it in [`routes/ai.php`](../../routes/ai.php)
instead: on the group wrapping all three of the endpoint's methods, and on the OAuth routes.

`FeatureRouteMiddlewarePinTest` walks the whole route inventory and fails on a feature-owned route
that is neither gated nor consciously allowlisted, so a route added later cannot dodge the gate. Its
dependency map names the gates a route needs beyond its owner's, owned or not, and a gate naming no
unit fails wherever it sits.

Deliberately **not** gated: the shared compose preview (its store path gates per feature), blocks,
member profiles, and the `/m/*` compat redirects (their canonical target answers).

## Classic surface

A 404 is the answer of last resort; the Classic screens stop offering the unit in the first place.
The navigation ([`NavigationService`](../../app/Services/NavigationService.php)) resolves each row's
target route and drops the row when that route carries the gate of a switched-off unit — **the
`routes/web.php` wiring is the ownership record, so there is no second list of route names here**,
and an unnamed alias or an out-of-prefix endpoint is covered for free. It also means ownership is
per row, not per nav: the message entry inside a member's local nav goes when messages go, and stays
when friends go. The gadgets do the same through
[`GadgetKind::feature()`](../../app/Gadgets/GadgetKind.php), and the group home, the member
settings nav and the home links ask the registry directly.

Resolution is per request throughout. The nav and gadget row caches never embed feature state, so
switching a unit takes effect without clearing them.

## Modern surface

The Inertia shell shares `enabledFeatures`, the resolved state of every unit
(`Feature::enabledMap()`, so a call site never re-applies the dependency); a guest gets every unit
`false`, so the prop discloses no toggle state. The nav sections, the
compose action, the dashboard sections and the member page read it and stop offering a
switched-off unit.

**Those checks are presentation only.** A disabled unit's data never enters the Inertia payload:
the controllers and the cross-feature aggregate queries skip the work and hand the serializers
empty collections, so an emptied section and a genuinely empty one are indistinguishable in the
JSON — hiding a section in React would otherwise ship the rows it hides. A feature's own queries
carry no check (their routes already answer 404); the constraint sits in the aggregate that reaches
across units — [`JoinedGroupActivity`](../../app/Features/Home/Queries/JoinedGroupActivity.php)
holds its own ([feature-modules.md](feature-modules.md#authorization-and-visibility)), the dashboard and profile
adapters hold the rest. `UnreadCounts` reports a switched-off unit's badge as zero, unqueried.

## Notifications

A switched-off unit sends nothing and shows nothing, and its stored rows are left alone.

**The send gate is `shouldSend()`**, contributed by
[`GatedByFeature`](../../app/Notifications/Concerns/GatedByFeature.php) to every notification that
implements [`FeatureNotification`](../../app/Notifications/FeatureNotification.php) — the one place a
notification names its unit. It cannot live in `via()` or `templateChannels*()`: those run when a
notification is *queued*, and `SendQueuedNotifications` replays the channels decided back then, so a
unit switched off in the meantime would never be re-read there. `NotificationSender` consults
`shouldSend()` immediately before every channel send, queued or not. The broadcast jobs bail early
too, but only to skip the audience walk. Account and security mail (password reset, registration,
the takeover alerts) belongs to no unit and always sends.

**The display filter is the `type` column** — the class each row was written by — applied by
[`VisibleNotifications`](../../app/Features/Notifications/Queries/VisibleNotifications.php) to the
feed, the header center's window and the unread badge count. Not the payload's `kind`: that is a
nullable JSON path, where a row missing the key falls out of both sides of a comparison and
disappears silently. `FeatureNotificationMap` lists the classes, and an architecture test walks the
feature notification namespaces so a class added later cannot skip either half.

Mark-all-read runs through the same filter, so **a hidden row stays unread** and returns exactly as
the member left it. Opening one 404s rather than redirecting to a switched-off unit's screen. The
member's notification settings drop a unit's kinds while it is off (`NotificationKind::isAvailable()`:
the category's unit, plus the friend unit for a friends-only variant); the stored opt-ins stay and
apply again when it returns.

## File delivery

A file is fetched by URL and no page mediates it, so
[`FilePolicy`](../../app/Policies/FilePolicy.php) refuses a switched-off unit's bytes where it
resolves the owning entity — otherwise a diary's images would still render while the diary itself
answers 404 ([feature-modules.md](feature-modules.md#authorization-and-visibility)). A topic or event
names its own unit and the parent chain does the rest. Avatars and banner images belong to no unit
and are never gated; a member-owned file that is not the avatar (an OpenPNE 3 upload) is gated by
login in the policy itself, not by a unit.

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

What does go is the **friend lenses other features own**, because a lens's purpose *is* the unit: the
friend diary feed (`diary.list_friend`, gated as `diary` **and** `friend`), the diary hub tab and the
dashboard digest of it, the friend-scoped gadgets, the friends-only notification variants (not offered,
and not fanned out once the switch is seen, so a member who kept only that variant hears nothing from
the kind until the unit returns), and the home feed's friend branch
([`TimelineFeedScope::apply()`](../../app/Features/Timeline/TimelineFeedScope.php), so its three
consumers follow from one place while the own-posts and all-members tiers stay). Three seams state the
dependency where the owning unit is a different one: `FeatureRouteMiddlewarePinTest`'s dependency map
(a route needing a second gate), [`GadgetKind::dependsOn()`](../../app/Gadgets/GadgetKind.php) (a
second unit per context — `activityBox` goes on the home, where it is the friend feed, and stays on a
profile, where it is the owner's own timeline) and `NotificationKindDefinition::$dependsOn` (read by
`NotificationKind::isAvailable()`, which the settings and each fan-out consult). Turning a broad kind
off while its friends-only variant is hidden turns the variant off too, so "Do not notify" stays that
when the unit returns; a direct message re-reads the choice when it is sent, so one queued before the
switch is still dropped.

## Upgrade

An upgraded site comes up with what OpenPNE 3 had switched off still switched off. Two sources feed
it: the `plugin` table (`opDiaryPlugin`, `opMessagePlugin`, `opTimelinePlugin`,
`opCommunityTopicPlugin`) and `sns_config.enable_friend_link`, carried by the
[`FeatureFlagUpgrade`](../../app/Upgrade/Steps/FeatureFlagUpgrade.php) steps.

**Only switched-off units are written.** OpenPNE 3 wrote `plugin` rows lazily, so an absent row is
an enabled plugin — the same reading OpenPNE 4 gives an absent `sns_settings` row. Carrying the
enabled rows as well would make the result depend on whether OpenPNE 3 happened to write one; a site
that never disabled anything migrates with no feature row at all.

`opCommunityTopicPlugin` shipped the topic board and events together; OpenPNE 4 toggles them
separately, so that one source row becomes two rows through two steps
(`PluginFeatureUpgrade` + `GroupEventPluginFeatureUpgrade`). Groups themselves have no
source: OpenPNE 3 could not switch the container off, so nothing is written and it stays enabled
while its disabled children carry their own state over.

Several steps write `sns_settings`, and the runner stamps `surface_mode` into it after the walk,
so each step declares the rows it owns
([`UpgradeStep::targetFilter()`](../../app/Upgrade/UpgradeStep.php)) and
[verify](../../app/Upgrade/Verify/UpgradeVerifier.php) counts only those. A feature step owns its
own keys **at `'0'`**, which also keeps the enabled rows the admin page materializes on its first
save out of the count — verify is the pre-switchover gate, so an operator switching something off
between the run and the check is outside its window.
