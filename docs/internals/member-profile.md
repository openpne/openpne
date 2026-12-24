# Member profile

The configurable member profile (OpenPNE 3 `profile`): an admin defines the fields and each member
holds a value per field with a per-value visibility. It is a [feature module](feature-modules.md)
under [`app/Features/Profile/`](../../app/Features/Profile) (member search lives in
[`app/Features/Member/`](../../app/Features/Member)), with the admin screen for field definitions
in [`Admin\Items\Profiles`](../../app/Admin/Items/Profiles.php).

## Field definitions vs values

A field definition is a [`Profile`](../../app/Models/Profile.php) row and a value is a
[`MemberProfile`](../../app/Models/MemberProfile.php) row. Captions and labels live in the
`*_translations` tables keyed by `(id, lang)`, the OpenPNE 3 Doctrine-I18n shape. **Preset** fields
(`name` starting `op_preset_`) take their structure and choices from
[`config/preset_profile.php`](../../config/preset_profile.php) through
[`PresetProfileService`](../../app/Services/PresetProfileService.php), not from the database. The
values table drops the nested-set columns (lft/rgt/level/tree_key) of OpenPNE 3's `member_profile`.

## Storage model

Upgrade, save, read and search must agree on one storage shape per `form_type`, or migrated and
freshly edited data read back differently:

| form_type | stored as |
|-----------|-----------|
| input / textarea / country_select / region_select | `value` |
| preset select / radio | the **choice key** in `value` (no option row) |
| custom select / radio | `profile_option_id` |
| checkbox | **one row per chosen option**, each with `profile_option_id` |
| preset date (birthday) | `value_datetime` |
| custom date | the composed `Y-m-d` string in `value` |

Every type but checkbox expects one row per member and field: `ProfileFieldValue` joins the rows and
reads the first one's visibility. Rows brought from OpenPNE 3 can be more than one until the member
saves the field, so every reader takes the audience from the first by id. An age, and the birthday in
the birthday box and in today's birthdays, come from that row alone; a search looks at every row's
value. A query asks through [`FieldRows`](../../app/Features/Profile/Queries/FieldRows.php).

A member who saves an `is_edit_public_flag` field empty from the profile editor or registration
keeps one row with no value (no option, `value` and `value_datetime` null) that carries only the
visibility, so the editor reopens at the audience the member chose; OpenPNE 3 also kept the root row
of an empty field. A checkbox has that row in place of option rows while none is ticked, and the
upgrade moves a checkbox root with no choice on such a field as such a row; an empty single-value
root it moves keeps `value` `''`. Deleting a custom option
([`DeleteProfileOption`](../../app/Features/Profile/Actions/DeleteProfileOption.php)) leaves such a
row on such a field where the option was a member's only choice there and its row carries a
visibility, or where it was the first of several rows whose visibilities differ (the editor then offers
the next row's choice); OpenPNE 3's foreign key cascade dropped a select or radio row with its
public_flag.

OpenPNE 3.8.14 and later clear a birthday by emptying `value` and keeping the old datetime; the
upgrade drops that datetime, so every reader of `value_datetime` sees only a birthday the member left
in place.

For a row without `value_datetime`, [`MemberProfile::storedDate()`](../../app/Models/MemberProfile.php)
reads no date where PHP would roll a zero or overflowing month or day into another one (`0000-00-00`
is November 30), but keeps year 0, so a birthday imported with its year withheld shows its month and
day, as in OpenPNE 3. No date input can hold that year, so the edit form shows the field empty, and
[`SaveMemberProfile`](../../app/Features/Profile/Actions/SaveMemberProfile.php) keeps such a row when
the field comes back empty, updating only its visibility. A member who wants it gone enters a full
date first and clears that.

## Visibility

Values use the shared [`Visibility`](../../app/Support/Visibility.php) scale.
`member_profiles.visibility` null means "follow the field's `default_visibility`", an OpenPNE
addition: OpenPNE 3 always stored a public_flag, and the upgrade leaves null only where it had no
valid one.

The effective visibility is the row's own only on an `is_edit_public_flag` field, and the field's
default otherwise. [`ShowProfile`](../../app/Features/Profile/Queries/ShowProfile.php) (through
`ProfileFieldValue::visibility()`), [`VisibleBirthday`](../../app/Features/Profile/Queries/VisibleBirthday.php),
member search, the self-introductions in its results
([`VisibleSelfIntroductions`](../../app/Features/Member/Queries/VisibleSelfIntroductions.php)) and the
front page's birthdays ([`BirthdaysOn`](../../app/Features/Profile/Queries/BirthdaysOn.php)) compute
it separately and must agree; each also drops an owner who blocks the viewer. In the first two a
guest reads at Open clearance and sees only `is_public_web` fields. Open is offered for a value only
on an `is_public_web` field, as in OpenPNE 3's editor
([`Profile::visibilityOptions()`](../../app/Models/Profile.php)).

## Profile page audience

Whether a signed-out visitor may open a member's profile page is two layers, as in OpenPNE 3: the
site's `SnsSettingKey::ProfileVisibilityPolicy`
([`ProfileVisibilityPolicy`](../../app/Features/Profile/ProfileVisibilityPolicy.php)) and the
member's own `members.profile_visibility` (OpenPNE 3 `profile_page_public_flag`), which the policy
overrides. [`ProfileAccess::isWebPublic()`](../../app/Features/Profile/ProfileAccess.php) answers it
from [`ProfilePageVisibility::effective()`](../../app/Features/Profile/ProfilePageVisibility.php);
the page's guest gate and the member link card ask it rather than reading the column.

The page gate and the field gate are separate: a guest let onto a web-public page still sees only
`is_public_web` fields, and each value keeps its own visibility.

The guest's Modern page carries only the 180px picture and no header image
([`MemberPageSerializer::guestPage()`](../../app/Features/Profile/Serializers/MemberPageSerializer.php)).
The avatar's size is what the page shows, not a limit on what a guest may fetch: image delivery
gates the file, not which listed size a viewer asks for.

## Telling an AI account apart

A screen that names a member beside what they wrote, sent or joined marks an AI account there. Modern
draws `AiChip` beside the name and a tag on the face, from the `isAi` the serializers carry; Classic
puts `<x-classic.ai-mark>` right after the name, which prints nothing for a human so that OpenPNE 3's
markup is unchanged. The types ask for `isAi` on Modern, and `ClassicAiMarkTest` finds a name without the mark in the
views. A sentence that takes the name as a string uses
[`MemberDisplayName`](../../app/Features/Member/MemberDisplayName.php).

An AI account takes no friend requests: nothing signs in as it to answer one. Its profile offers no
request and [`SendFriendRequest`](../../app/Features/Friend/Actions/SendFriendRequest.php) refuses
one. A request sent before this was refused stays on the sender's list, where it can be cancelled.
Direct messages are different, since an AI reads and answers them over [MCP](mcp.md).

## The owner of an AI account

An AI account's profile names the member it belongs to and links to their page, so that a reader
knows whose AI it is: under the name on Modern, as the row after the nickname in Classic's profile
box, and as `owner` in the MCP `read-member-profile` tool.
[`OwnerDisclosure`](../../app/Features/AiAccount/OwnerDisclosure.php) answers it for all of them.

- **A block changes nothing.** A viewer the owner has blocked still reads the name, as they read it
  on what the owner writes in someone else's space, and the link answers 404 like every page about
  the owner ([feature-modules.md](feature-modules.md#authorization-and-visibility)). A name left out
  for that viewer would tell them of the block.
- **A suspended owner, or one whose withdrawal has started, is still named**: they are a member until
  the row is deleted, and their AI accounts are deleted before it.
- **A guest** is told the owner only where the owner's own page is open to guests.

A site that already had AI accounts when the update to this version ran starts showing owners on a
later day, at least 14 full days ahead. The migration stores that day as `ai_owner_shown_from` in
`sns_settings` and writes each owner a notification row that names it, which opens their list of AI
accounts, where the day is shown until it comes. It is one day for the whole site, so an account made
in between waits for it too. New code on a database where that migration has yet to run names nobody. The migration sends no mail or web push, so that migrating a copy of a
site reaches nobody.

## Age (derived from the birthday)

The age is derived from the `op_preset_birthday` value, never stored, and is gated separately from
that field by the member's `AgeVisibility` preference.
The birthday field displays and searches month/day only (like OpenPNE 3's `XShortDateJa`), so the
birth year reaches a viewer as the age, which
[`VisibleAge`](../../app/Features/Profile/Queries/VisibleAge.php) and the search's age criterion
gate; OpenPNE 3 likewise gated its search by birth year on the age flag. `VisibleBirthday` is gated
by the field's own visibility instead, since its caller, the birthday gadget, uses only the month
and day.

The owner sees their own Members, Friends or Private age, a divergence from OpenPNE 3's
`getAge(true)`, which hid even a Private age from its owner. An Open age also needs the
`AllowWebPublicAge` setting, as OpenPNE 3's `getAge()` gated a web-public flag on that admin
setting; without it the age is shown to nobody, the owner included.

## One validation + save path for edit and registration

Profile edit and registration validate with
[`ProfileFieldRules`](../../app/Features/Profile/ProfileFieldRules.php) and store with
[`SaveMemberProfile::saveFields()`](../../app/Features/Profile/Actions/SaveMemberProfile.php), so
they cannot drift. Each caller passes its own field set, edit `is_disp_config` and registration
`is_disp_regist` ([`CreateNewMember`](../../app/Actions/Fortify/CreateNewMember.php)), and only that
set is saved. Registration offers the same per-value visibility selector as edit, as OpenPNE 3's
`MemberProfileForm` built both from one widget builder.

## Edits by an administrator

Off until a site turns on `SnsSettingKey::AdministratorsEditMembers` in the member privacy settings. Administrators then change
the nickname and every profile item from the member list, one member at a time or one item to the same value for several
([`EditMemberByAdministrator`](../../app/Features/Profile/Actions/EditMemberByAdministrator.php)). What holds:

- **Never the email address, the login ID or the password.** An address or a password would let an administrator into any account
  ([security.md](security.md), "Lockout recovery").
- **The member knows.** The forms for editing a profile and for registering say that administrators can change what is entered,
  and each edit writes a feed row in its own transaction, so none stands untold. The row names the items and no administrator, is
  no kind of the catalog, so nothing turns it off, and is never mailed. For an AI account its owner gets it.
- **The audience of a value is the member's.** An edit writes back the stored one, null included. The administrator is shown it.
  While the site fixes the audience of an item, the choice made before stays stored, on the member's own save too.
- **Only what was changed in the form is sent and saved**, so a page left open does not undo what the member has changed since.
- **The member may change it back.** Nothing locks a value.
- **A unique item and the nickname are for one member at a time.**

The operation history keeps the names of the items and never what they held. AI has no tool for this and may not propose the setting.

## Member search

[`SearchMembers`](../../app/Features/Member/Queries/SearchMembers.php) (OpenPNE 3 `/member/search`)
applies the effective visibility and the age gate in SQL, so a match cannot probe a value the viewer
could not otherwise see. A field no other member could match (default Private and not
member-editable) is left off the form, as OpenPNE 3's `is_check_public_flag` did.
