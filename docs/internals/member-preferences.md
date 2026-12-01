# Member preferences & config

Per-member preferences (OpenPNE 3's `member_config` grab-bag, retyped), stored in
[`member_preferences`](../../database/migrations/2026_06_04_000000_create_member_preferences_table.php).

Not every OpenPNE 3 `member_config` use lands here. Identity-bearing / hot-path attributes are
typed `members` columns instead (e.g. `locale`, read every request by
[`SetLocale`](../../app/Http/Middleware/SetLocale.php), or `avatar_color`, serialized wherever a
member row renders); notification opt-ins have their own store (see
[notifications.md](notifications.md)). This store holds the feature-scoped preferences that are
neither.

## The typed registry

[`PreferenceKey`](../../app/Support/PreferenceKey.php) is the list of preferences: the enum case
value is the stored `key`, and each case declares its default, its value codec, and its OpenPNE 3
origin. A row is [`MemberPreference`](../../app/Models/MemberPreference.php); the
`(member_id, key)` unique keeps it to one row per preference.

An **absent row means "follow the default"**, so changing a key's default applies to every member
without a row for it. Writing a value equal to the default is therefore not a reset:
`resetPreference()` / `resetPreferredSurface()` delete the row.

## The config page

The page is Classic + Modern ([`MemberConfigController`](../../app/Features/Member/MemberConfigController.php),
canonical `member.config`).

- **Age visibility.** On Modern the setter lives on the profile-edit form and is persisted as shown
  whenever that form is saved: the default is a hardcoded Private with no operator default to keep
  following, and the form showed a concrete value the member affirmed by saving. That a save while
  web-public age is off persists the clamped Members over a stored Open is accepted, as the
  fail-closed direction.
- **Language** reuses the shared [`locale.switch`](../../routes/web.php) endpoint (durable
  `members.locale` write + the Inertia hard-navigation it already needs), not a field on this
  page's own form.
- **Surface** is a binary Classic/Modern choice, preselected to
  [`SurfaceResolver::desktopSurface()`](../../app/Support/SurfaceResolver.php). Where both surfaces
  are served a phone gets Modern, so the caption says the choice is for a desktop. There is
  deliberately no user-facing "follow the default" option: that abstract state has no user-side
  signal to follow (unlike a device-linked dark-mode "auto") and tested poorly. The unset state
  survives in data because `updateSurface()` pins only an actual change.
- **Autoplay animated pictures** is offered on Modern only, while the image processor keeps frames.
  Its endpoint, `member.config.autoplay`, is not gated on the processor, since a value stored under
  GD is harmless and takes effect once frames are kept.

## Upgrade

[`MemberPreferenceUpgrade`](../../app/Upgrade/Steps/MemberPreferenceUpgrade.php) loads the names
`PreferenceKey::upgradableCases()` derive; what happens to every other `member_config` name is
reported by `StepRegistry::memberConfigDispositions()`.
