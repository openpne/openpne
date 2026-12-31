# Administrators as members

An administrator is a member holding the administrator role: they sign in as a member, and the
role opens the admin panel at `/admin` in that same session ([sessions.md](sessions.md)). On the
member pages an administrator is a member like any other, except that they can be neither withdrawn
nor have login rejected ([Who can hold the role](#who-can-hold-the-role)), that they may delete any
timeline post they can read ([timeline.md](timeline.md#who-may-delete)), and that the pages they see
link them to the panel ([Links between the realms](#links-between-the-realms)).
The threats the panel's entry answers are in [security.md](security.md), "Administrators".

## The admin panel

`Member::canAccessAdmin()` is true for a member holding the role who is not an AI account and whose
login is not rejected. `EnsureAdministrator` asks it on every admin-realm request
([sessions.md](sessions.md), "Realms"), from the `web` group. Before the role it runs `auth.session`,
which signs out a session whose password has changed since it signed in; it is the only
`auth.session` on the admin realm. After the role it asks for [the panel's
entry](#the-panels-entry). A guest is sent to the member login
and, once signed in, back to the URL they asked for; a member the panel refuses gets 403. The only
admin-realm route it leaves alone is `/admin/logout`; an
architecture test lists every admin-realm route and requires the gate ahead of route-model binding
on each. The panel has no login page of its own; `/admin/login`
redirects to `/admin`.

- **Logging out of the panel** logs the member out and lands on the member login. So it does for a member
  whose role was taken while the panel was open; every other address of the panel gives them 403.
- **Authorization is the gate.** No screen of the panel asks the member policies, which would judge the
  administrator as the content's reader or author. One thing is kept back: the body of a diary or a timeline post whose
  visibility is the author only, and what hangs on it, cannot be read there (`PostReading`), while its row can be
  found by its title or author and deleted; the search does not look into what cannot be read. No code names an `admin` guard, which an
  architecture test holds.
- **The panel's language** is a session toggle (`/admin/locale/session`) under a key of its own,
  as OpenPNE 3 kept the admin culture apart from the member's in either direction
  ([i18n.md](i18n.md)): it never writes `members.locale`, and the member pages' toggle never
  writes it. The whole panel follows it.
- **The dashboard** opens with what the site still needs, while anything is left
  ([runtime.md](runtime.md#site-check)), and reminds an administrator holding no second factor to add one in the member
  settings, and one holding a factor but no usable recovery code to make some. Nothing in the panel polls, so a dashboard left open does not
  keep [the panel's entry](#the-panels-entry) open.
- **Registering through an administrator invite** lands on the panel, whatever URL the visitor
  asked for before. One who registers with an external account passes the panel's entry first.

## Links between the realms

The member pages link an administrator to the panel: Modern below the sidebar's scrolling list and
in the phone menu's nav list (`AdminPanelRow`, from the shared `auth.user.canAccessAdmin` prop), Classic
in a bar above every page drawn for a GET and in the settings side menu (read in Blade). The administrator may hide the
bar for themselves (the `ClassicAdminBar` preference); the side menu then also offers to show it again.
Another member's profile also links to that member's row, the panel's member list narrowed to them
(`MemberListScreen::urlFor()`), and offers no operation itself. That row's menu leads the other way, to
the profile, and to what the member wrote (`ContentList::MEMBER_FILTER`).
All of them ask `Member::canAccessAdmin()` of the viewer, so no member page tells one member that
another is an administrator. The panel's sidebar opens with the way back to the site
([Admin navigation](admin-navigation.md)). The links are display only: the panel's gate and entry
decide on arrival as for any URL.

## The panel's entry

A member session alone does not open the panel: it must also hold the entry mark
(`App\Auth\AdminEntry`), which lasts `SESSION_LIFETIME` minutes (120 by default) from the last
admin-realm request. `EnsureAdministrator` checks it after the role on every
route it gates, and each request it lets through starts the period again. One made beside the page, such as the look
editor's `render`, does so only once a tenth of the period has passed, so that it stores no session while a save is running
([sessions.md](sessions.md), "What is flashed for the next page").

- **A proof stamps it.** The entry screen (`/member/admin-entry`, Classic and Modern) asks for a
  member re-authentication proof under the purpose `admin-entry` ([security.md](security.md),
  "Member re-authentication"): the password with the TOTP factor or an unused recovery code, or a
  passkey. A login stamps it too when `url.intended` is on the admin realm, as for a guest
  sent from the panel to the login and for a registration through an administrator invite, which
  sets it before logging in; any other login does not.
- **Bound to what it was proven against**: the member, the role generation, the password hash and
  the login it was stamped in, which it no longer opens once that login has ended
  ([security.md](security.md), "Grants"), even in a session saved back by a request still running at
  the logout. A revoke followed by a grant, or a new password, voids it; a passkey proof given for the entry but
  not yet spent is voided by any grant or revoke, or a new password.
- **A fresh proof for three actions.** Making an administrator and removing a member's two-factor
  authentication leave a way in that outlives the session, and exporting the member list carries
  every address and profile value off the site; all three are rare, so they also need the
  mark's `proven_at` to be within 15 minutes (`AdminEntry::provenRecently()`). Only a stamp sets `proven_at`; the
  requests that keep the mark alive do not move it, and a mark stamped before it existed has none.
  The member list asks the server for it before it opens the dialog (`FreshProof`), and the server checks
  it again whenever the operation or the export runs, since a dialog can stay
  open past the window. A stale proof changes nothing and moves the window to the entry with
  `?again`, which shows the form over a live mark, and from there back to the page. The
  administrator chooses the action again; carrying it over would skip its confirmation.
- **A second factor, where the host requires one.** With `OPENPNE_ADMIN_REQUIRE_TWO_FACTOR=true` no
  mark opens anything for an administrator holding neither a confirmed authenticator app nor a
  passkey (`Member::holdsSecondFactor()`); the check is in `AdminEntry::holds()`, so it is asked on every
  request the gate sees, whatever draws the screen, and removing the last factor closes the panel
  at once. The entry screen then shows, in place of the form, the way to set either up in the member settings.
  Completing that set-up on the way to the panel stamps the mark: it has just taken the member's
  re-authentication and the new factor, and an authenticator app's code is refused a second time. The page showing the new recovery codes then links to the
  panel's page that was asked for. A login or proof
  given before that stamps nothing. The member pages, and what the role allows there, stay open.
- **A lapsed mark** sends a page visit to the entry screen, a visit within the panel with the whole
  window. The entry returns to the page visited, or else to the
  last page the session opened when that is on the admin realm, or else to the panel's front. Any
  other request (an image, an upload, a background fetch) gets 403. What a form held is lost, as when the
  panel's own session used to expire.

## The role

Two columns of `members`: `admin_granted_at` (null when the member is not an administrator) and
`admin_generation`, which steps by one each time the role is actually granted or revoked and never
goes down. Granting an administrator again writes nothing, so the generation, unlike the time, tells
a grant made after a revoke from the one before it. There is one tier: every administrator has the
same powers. `App\Features\Member\Actions\GrantAdministrator` and `RevokeAdministrator` write the
role, and registration through an invite does ([Inviting an administrator](#inviting-an-administrator)).

## Who can hold the role

A grant is refused for an AI account, a member whose login is rejected, and a member being
withdrawn. An administrator can be neither withdrawn (by themselves or from the panel) nor have
login rejected, so revoking is the only way an administrator is lost and [the last-administrator
rule](#the-last-administrator) holds there alone. The panel hides both actions for an administrator,
the withdrawal form answers 403, and `WithdrawMember` and `RejectMemberLogin` throw
`AdministratorRoleHeld` for a grant that lands after the caller looked.

A withdrawal first commits `members.withdrawal_started_at` under the member row's lock, before
anything is purged, and refuses an administrator there. The same commit ends the member's sessions and
every token of theirs and of their AI accounts. The mark stays if the withdrawal stops part
way, so a half-purged member is never granted the role; it goes with the row.

## The last administrator

`openpne:admin:revoke` refuses to revoke the last administrator. A revoke from the panel also
refuses the actor's own role, and a grant or revoke from the panel is refused when the actor is no
longer an administrator by the time it takes its locks (the `actor` argument of both actions).

## Locks

Every grant and revoke, and an administrator's removal of a member's second factors or external accounts, locks all
administrator rows (`AdministratorLock`), then the target member's row, in one transaction, so a revoke
committed first refuses the revoked administrator's next one. A registration's grant takes neither: it writes the row it has just inserted,
and an administrator added can break no rule a revoke checks. A withdrawal's mark and a login rejection lock the member's row and
then those of their AI accounts ([mcp.md](mcp.md)). So a
grant and a ban, or a grant and a withdrawal, of one member serialize on that row, and each re-reads
it under the lock: a ban committed first refuses the grant, a grant committed first refuses the ban.
On MySQL under REPEATABLE READ, the administrator rows are read through the index on
`admin_granted_at` with gap locks. While a grant or revoke is open, every insert into `members`, a
registration among them, waits for it. A grant's or revoke's own write to that index can deadlock
with another grant or revoke on those gaps (two grants on a site with no administrator yet do not
even wait for each other first); InnoDB rolls one back, and both actions run their transaction again
(`attempts: 3`), so a caller sees the deadlock only if it repeats. Laravel retries only the outermost
transaction, so none of these actions may be called inside another one. SQLite has no row locks; its writes
are serialized instead.

## Inviting an administrator

`openpne:admin:invite <email> [--json]` prints a registration link and writes an administrator
invite for the address, in the transaction that writes the link and under the capacity lock
([capacity.md](capacity.md), "Reservation"). It refuses a site at capacity and an address a member already
has (grant that member the role instead). The address is asked again at the end of the transaction,
so a registration that commits first leaves the command failing with neither a link nor an invite
written. Stdout carries only the URL, or one line of JSON
`{"email","url","expires_at"}`; every failure and the note go to stderr. A login ID can stand in the place of the
address ([security.md](security.md#registering-without-an-address)), and the line then has `login_id` instead of `email`.

- **The invite belongs to the address, not to the link.** `admin_role_invites` holds one row per
  address with its expiry, the link's lifetime from the moment it was issued
  (`OPENPNE_REGISTRATION_TOKEN_TTL_MINUTES`). A registration of the address while the invite is live
  grants the role, through whichever link: one link per address means a newer self-registration or
  member invite replaces the operator's link, and a mark on the link would let anyone erase the invite
  by asking again. Whoever completes a newer link read the address's mailbox or was handed a link an
  operator printed, so they are the address's holder all the same. Changing a member's address never grants the role.
  For the same reason the panel's list of pending links leaves such an address out and will not
  revoke its link until the invite is used or expires; `openpne:admin:invite <address> --cancel` ends
  the invite and the link together.
- **Closed sites.** The invite is issued in every registration mode, `closed` included, as the way
  back in when no one can reach the panel. Its link has a source of its own,
  `admin_role_invite`, which completes in any mode only while the address's invite is live. In
  `closed` nothing else completes: a link of another source to an invited address answers 404 like
  any other ([security.md](security.md), "Registration links").
- **Completing.** The transaction that creates the member re-reads, under lock, the link (still the
  address's current one and within its lifetime) and the invite, and checks the mode against both,
  reading it from its row under a shared lock so a mode change commits wholly before or after.
  A link replaced meanwhile creates no one. An invite that lapsed meanwhile refuses the invite's own
  link in every mode, and any link in `closed`; another link elsewhere registers a member without the
  role. A live invite is deleted as the role is set.

## The registration screen

Every page drawn at a link to an address with a live invite draws nothing an operator or a package
put in the shells: the Classic HTML slots, footer, banners, side-banner gadgets and custom CSS, the
Modern inserts, and every layout hook on both surfaces ([layout-hooks.md](layout-hooks.md)). That is the completion
screen, the paused screen that stands in for it on a full site, and an error page at the same URL:
`ShellInsertions` decides from the route and its token, so the 419 of a form left open past the
session holds too. Every completion screen shows the address in a read-only field with
`autocomplete="username"`, so a password manager files the new password under it, and the route
carries `no-store` ([security.md](security.md), "Response headers").

## Operation history

`admin_operations` holds one row per operation an administrator carries out: on a member, on what
another member wrote, or on the site's settings. The panel lists it under System to every
administrator, since there is one tier, and offers no way to change or remove a row; whoever can
write to the database still can. A row goes after a year (`AdminOperation::KEPT_YEARS`), with the
rest of the [scheduled cleanup](runtime.md#scheduled-tasks).

- **What a row leaves out.** Never the title or text of what was deleted, which would outlive its
  deletion there; never a setting's value, only which items changed; never an email address. Members
  are named by id alone, with no foreign key, so a withdrawn member leaves no name behind and the row
  outlives them. Group names and the names of items administrators set up are kept.
- **What is not recorded.** Looking at something, except that a member list export is recorded; a
  settings save that changes nothing; and what an administrator does on the member pages as any member
  can, such as deleting their own post there. A withdrawal cut off part way is recorded when it is finished.
- **Where it is written.** What is created, edited, put in order or deleted is recorded through one class,
  [`PanelOperationRecorder`](../../app/Admin/Operations/PanelOperationRecorder.php), which tells an edit
  from a save that changes nothing; a new kind of thing needs a case in `AdminOperationSubject` for its
  name. A settings page takes a `SettingsSnapshot` before its save and
  records the difference after it; one whose form is a single setting group extends
  [`SettingsScreen`](../../app/Admin/Settings/SettingsScreen.php), which does so for it. Every [`ItemsScreen`](../../app/Admin/Items/ItemsScreen.php) is
  recorded by the controller they share, through the same recorder. The row of a settings page holds the class's short name, by which the history finds the screen's label. Any other operation calls `RecordAdminOperation` where it is done:
  the member actions, the panel's own actions, the timeline's delete on the member pages and the
  `openpne:*` commands that act on a member or a setting, which have no administrator to name.
- **After the operation, never instead of it.** The row is written once the operation is durable, and
  a row that cannot be written is reported to the application log while the operation stands. The same
  operation goes to the [security log](logging.md#security-events), as `admin.operation` unless it has
  an event of its own there, so shipping that file off the host keeps a copy no one on the site can reach.

## Command line

`openpne:admin:list --json` prints one line, a contract hosting automation reads:
`{"members":N,"admins":[{"id","email","login_id","name","two_factor","passkeys","granted_at"}],"invites":[{"email","login_id","expires_at","expired"}]}`.
`members` counts every row of `members`, AI accounts included. `email` and `login_id` are null where there is none; an invite has one of the two. `two_factor` is
`Member::holdsSecondFactor()` and `passkeys` the member's count of them. Times are ISO 8601 in UTC. `invites` holds the
administrator invites with their expiry, an expired one with `expired: true` until it is swept
seven days later, whether or not housekeeping has run.

A locked-out administrator recovers as a member does, with a password reset by mail, a recovery
code, another administrator removing their second factors in the panel, or
`openpne:member:disable-mfa` (where a second factor is required, they then sign in with the password
and set up a new one; the requirement can stay on); one who lost the mailbox needs `openpne:member:change-email`, and one no mail
reaches, without a password reset code, `openpne:member:password-page`. When no member who can open the panel is left,
`openpne:admin:grant` gives the role to one, and `openpne:admin:invite` to an address that is not
a member yet.

## When someone leaves

`openpne:member:cut-off <member>` (`CutOffMember`) ends every way one member has into the site: the role, the sign-in, open
devices, the tokens of the member and of their AI accounts, where those AI accounts send calls, and the invite links and invitations
they made. The account and its posts stay, and the member list can allow the login again.

- **The last administrator is refused**, before anything changes.
- **Member 1 can be cut off**, and have login rejected in the panel, once they hold no role: it is most often who set the site up. As in OpenPNE 3, they cannot be withdrawn.
- **What nothing ties to the member is shown, not touched**: the other administrators, pending administrator invites and invitations sent from the panel (which record no maker), and
  inserted HTML, a home notice, login message or policy written as HTML included.
- **It does not reach what they know.** Whoever had the server or a backup has the keys: [security.md](security.md#replacing-the-sites-keys).
