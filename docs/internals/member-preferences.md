# Member preferences & config

Per-member preferences (OpenPNE 3's `member_config` grab-bag, retyped), stored in
[`member_preferences`](../../database/migrations/2026_06_04_000000_create_member_preferences_table.php).

Not every OpenPNE 3 `member_config` use lands here. Identity-bearing / hot-path attributes are
typed `members` columns instead (e.g. `locale`, read every request by
[`SetLocale`](../../app/Http/Middleware/SetLocale.php)); notification opt-ins have their own store
(see [notifications.md](notifications.md)). This store holds the feature-scoped preferences that
are neither.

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

- **Saved as chosen.** On Modern a choice among a few is saved by the click or tap that makes it, with
  no save button. The arrow keys, which choose in a native radio group, only move the focus there, and
  Space or Enter chooses: each step would otherwise save, an audience of the whole web included. Use
  [`InstantRadioGroup`](../../resources/js/components/ui/instant-radio-group.tsx) for such a setting.
- **Age visibility.** On Modern it is saved with the profile-edit form, as shown even when unchanged:
  the default is a hardcoded Private with no operator default to keep following, and the form
  showed a concrete value the member affirmed by saving.
- **Language** reuses the shared [`locale.switch`](../../routes/web.php) endpoint (durable
  `members.locale` write + the Inertia hard-navigation it already needs), not a field on this
  page's own form.
- **Surface** is a binary Classic/Modern choice. There is deliberately no user-facing "follow the
  default" option: that abstract state has no user-side signal to follow (unlike a device-linked
  dark-mode "auto"). The unset state survives in data because `updateSurface()` pins only an actual
  change.
- **Autoplay animated pictures**: its endpoint, `member.config.autoplay`, is not gated on the image
  processor, since a value stored under GD is harmless and takes effect once frames are kept.
