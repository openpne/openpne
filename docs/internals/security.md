# Security

The secrets a site holds and the algorithms in use are in [keys.md](keys.md); what is held about members,
and for how long, in [personal-data.md](personal-data.md).

## Administrators

An administrator is a member holding the role ([administrators.md](administrators.md)) and signs
in as any member does, so everything below about members holds for them.

- **The entry.** A member session opens the panel only within `SESSION_LIFETIME` idle of the last
  admin-realm request; after that the panel asks for a re-authentication proof
  ([administrators.md](administrators.md), "The panel's entry"). This bounds what a session left
  signed in on a shared device or taken from one opens, for the 30 days a member's session lasts; a
  stolen session that is used within the period keeps it open. Making an administrator and removing
  a member's two-factor authentication also need the proof to be under 15 minutes old, since each
  leaves a way in that outlives the session.
- **Two-factor is not required unless the host says so.** `OPENPNE_ADMIN_REQUIRE_TWO_FACTOR=true` keeps the panel closed to an
  administrator without a second factor ([administrators.md](administrators.md#the-panels-entry)). It is the host's setting, so
  no administrator can turn it off. The first factor is still set up on the password alone, so
  whoever has the password of an administrator who never set one up can set up their own; the mail
  about it carries the link that takes it back. By default, the dashboard reminds an administrator holding no second factor
  to set one up, and one holding a factor but no usable recovery code to make some. Without a factor, or with one registered in the last seven days
  ([Taking back a registration](#taking-back-a-registration)), whoever reads the administrator's mailbox can reset the
  password and open the panel. This deviates from NIST SP 800-63B-4's AAL2-for-administrators SHOULD: a
  requirement on every site is impractical for the operator population.
- **The login page and the entry screen are member pages.** On a site with
  `OPENPNE_OPERATOR_RAW_HTML`, their Classic slots and the Modern inserts print an administrator's HTML, so one
  administrator's script can read another's password as it is typed, and a script on any member
  page can drive the panel in an administrator's session
  ([Administrator content](#administrator-content)). Every administrator has the same powers, so
  neither gives one a power they lack.

## Member two-factor authentication

Members get **opt-in TOTP** through Fortify's two-factor feature in confirm mode: a secret whose
set-up was never confirmed is inert at login, so a member cannot lock themselves out by starting
set-up and walking away. The verification window is one step either side, and Fortify caches an accepted code, so it
cannot be replayed inside it. The challenge POST is throttled per challenged member (`two-factor`), not per IP: the
adversary at this step already holds the password, so the guess budget must not scale with attacker
IPs. A recovery code sent alone counts per session instead: it is too long to guess, and other
people's attempts must not keep a member from using theirs. The GET is unthrottled so a refresh
cannot burn the budget. [The sign-in code budget](#the-sign-in-code-budget) bounds the codes in all.

- **No "remember me."** The `member` guard issues and reads no recaller cookie; a member stays
  signed in through the session ([Session lifetime](#session-lifetime)), which exists only after
  the challenge succeeds.
- **Recovery codes stand in for the second factor, whichever it is**, so they belong to a member
  holding a confirmed TOTP factor or a passkey (`Member::holdsSecondFactor()`). The first such factor
  mints a set as it is confirmed or registered; a later one mints nothing, and the member makes new
  ones with a step-up of their own. Removing the last factor clears them, and so does disabling a
  confirmed TOTP factor (Fortify's own clear, kept so that a set handed out with it never outlives
  it); starting or cancelling a set-up leaves them as they were.
- **Recovery codes are encrypted, not hashed** (Fortify compares a used code in plaintext). They are
  shown once, on the recovery codes page, and the session carries only a fingerprint of the stored
  set (`RecoveryCodesPage`), so a set replaced since is not shown. Modern hands them over as Inertia
  page flash, which is kept out of the browser history and, unlike Inertia's default since 3.8, not
  put back into the session when an asset version change discards the page, nor left there when
  building the page fails; the response that shows them is `no-store`, and both surfaces wipe them
  when the back/forward cache stores or restores the page. A used code is deleted rather than
  swapped for a fresh one (`Member::replaceRecoveryCode` overrides Fortify): under show-once display
  the member could never learn the replacement, so the unused count would stay at a phantom maximum
  while their saved codes dwindle.

**Management endpoints are this app's own**, not Fortify's: `FortifyServiceProvider` calls
`Fortify::ignoreRoutes()` and `routes/web.php` declares only the routes the app uses
(`FortifyRoutesTest`). Fortify's `/user/two-factor-*` endpoints would enable or disable the factor
without this app's re-authentication and revocation contract:

- **Re-authentication is per flow** ([Member re-authentication](#member-re-authentication)).
  Set-up starts at the identity check, whose grant is bound to the secret it rotates in
  (`MfaSetupBinding`); the confirm spends that grant with the pending factor's code. Disabling a
  live factor and regenerating recovery codes ask every time, in the identity check that runs them.
  Cancelling an inert pending set-up demands nothing, since it gates nothing, and so must change
  nothing else either.
- **The secret is shown once**, in the answer to the check (and on Classic in the page a wrong code
  re-renders against the same grant), never in a GET; those answers are `no-store`, and both surfaces
  wipe it as they do recovery codes. A set-up left unconfirmed shows no QR again: starting over
  rotates the secret.
- **`members.mfa_setup_version` counts set-ups**: a start, confirm, cancel or disable, an
  administrator's included, moves it. The check and a cancel name the version their page was drawn
  at, so a page from before another tab's change starts nothing (`ReauthStale`) and cancels nothing.
- **State is re-derived, and mutated, under a row lock.** Each state-dependent action re-reads the
  member `FOR UPDATE` inside its transaction, re-checks the state the FormRequest validated against
  (decided on a snapshot taken before the controller), and hands that locked row to the Fortify
  mutation, whose own state guard would otherwise silently do nothing against a stale instance. A
  concurrent change that invalidated the snapshot fails closed, rather than removing a now-live
  factor with no proof or minting recovery codes for a factor a parallel disable just removed.
  Whether a factor is the member's first is read under the same lock, so a confirm and a passkey
  registration racing each other mint one set.
- **Live-factor changes revoke**: confirming and disabling a live factor end the member's other
  sessions in the same transaction. Regenerating recovery codes and cancelling a pending set-up
  revoke nothing (the factor is unchanged). The management POSTs share one per-member budget
  (`mfa-manage`), keyed by member for the same reason as the challenge.

**Lockout recovery** escalates in three layers, beside [the link that takes back a recent registration](#taking-back-a-registration): the recovery codes; an administrator removing the
member's second factors in the panel (`DisableMemberMfaByAdministrator`); and, for an administrator
with nobody else to ask, `openpne:member:disable-mfa`, with server access as the trust boundary. The
panel is the delegable path: member support is the administrator's job, and the command line is not
offered to administrators. The self-service password reset removes no second factor; a
member who lost the password too has the factors removed first, then resets it. Nor does
[a reset without mail](#a-forgotten-password-without-mail).

**A lost mailbox** is the command line's alone. The password reset goes to the registered address, so
a member who can use neither it nor the password is let back in by `openpne:member:change-email`, which
sets an address the operator vouches for; the member then resets the password there. As with a change
the member confirms, their sessions, a reset link, a pending address change and the links that take back a registration end, and second factors
stay. The old address is told, without the new one, since a lost mailbox may be someone else's by
now, and the security log records both (`email.changed`, `via` `cli`). The panel names the command
nowhere and has no counterpart, for the reason below.

**Removal by an administrator** asks nothing of the member: whether the request comes from them is
the administrator's judgement, which puts administrators inside the boundary a member's two-factor
authentication guards. It takes every second factor, recovery codes included
(`ForceDisableMemberMfa`, shared with the command line) and ends the member's sessions, while OAuth
and MCP tokens stay. The member is mailed (`mfa-disabled`) and the security log
records the administrator, but an administrator can edit that template and the log is on the
server, so neither tells a member about a malicious administrator. The action is not offered on the
acting administrator's own row and is refused there when it runs; other administrators and banned
members are valid targets, since removing their factors gives the panel no power it lacks and a ban
is enforced on every request.

**Removal alone opens no account to the panel**, because nothing in the panel sets a member's
password or address or signs in as them (`MemberEmailWritersTest` for the address): the member list has no page for one member and only
the operations of `MemberOperation`, which `MemberOperationsTest` pins. Adding any of those would make removal a direct takeover, as
would delivering a second factor or a one-time access code to the administrator.

Accepted residual: whoever has the member's screen while a set-up is shown can confirm it within
its grant's ten minutes.

No setting requires a second factor of members: it is the member's choice. The host can require one of
[administrators](#administrators).

## Member passkeys

The engine is `laravel/passkeys` (shipped with Fortify) on `web-auth/webauthn-lib`; this app parses
no WebAuthn itself. The package defaults are kept: discoverable credentials, **user verification
required**, attestation `none`. Fortify's provider suppresses the package's routes and the app
declares its own, as with two-factor. The package reads the owner from `passkeys.user_id` while its
trait would infer `member_id`, so `Member::passkeys()` pins `user_id`.

- **A passkey is both factors.** User verification is required and webauthn-lib rejects an
  assertion whose UV flag is unset, so a passkey proves the authenticator and its local unlock, a
  multi-factor cryptographic authenticator in NIST SP 800-63B's terms. Signing in with one skips the
  TOTP challenge.
- **A passkey holder's password needs a second proof** (`App\Auth\RequireSecondLoginProof`, bound
  over Fortify's two-factor pipeline step, so it runs only while that feature is on): a confirmed
  TOTP factor takes the TOTP challenge, otherwise the passkey challenge
  (`App\Features\Auth\PasskeyChallenge`) asks for one of the member's passkeys or a recovery code.
  The branch is taken after the password verified, so the login form does not reveal who holds a
  passkey. The pending challenge has its own session slot, never Fortify's `login.id`, and every
  step re-reads the member, the proof itself under the member's row lock, so a change committed
  before the proof commits (`PasskeyChallenge`) ends the challenge and the member signs in again;
  the sign-in itself follows that commit. Its routes are serialized per session (`block()`), since
  each request writes the whole session back. The ceremony is discoverable, as at the login screen,
  and the assertion is then verified against the challenged member; its challenge is refused a
  second time through the cache, not the session, where a replayed cookie would bring it back. Recovery codes are throttled per challenged member
  (`passkey-challenge`), as at the TOTP challenge. Accepted residual: a phishing proxy can relay a
  recovery code in real time.
- **Sign-in runs the package's own controller** (`PasskeyLoginController` extends it), which verifies the assertion and calls the guard
  directly, never entering Fortify's login pipeline; so the ban and AI-account refusals of
  `AuthenticateMember` are re-applied in `Passkeys::authorizeLoginUsing()`
  (`FortifyServiceProvider`). The package verifies before it asks, so a refused member's attempt
  still advances the passkey's `last_used_at`. A row with no password is not refused here: a passkey
  is a credential of its own. There is no username step, hence no enumeration surface; the login
  POST is throttled per IP (`passkey-login`) as abuse hygiene, and the options GET is not, since
  the login page's autofill fetches it on every view. The challenge is one session slot pulled on
  submit, so a second options fetch (another tab) invalidates the first ceremony.
- **The login form waits for the page's own options request** (`passkeyOptionsAnswered()`, 10 seconds at
  most). Both requests write the whole session, and a password manager can send the form first. The late
  answer would then put the guest's session cookie back after the login, or drop the member who still owes
  a second factor from the session, and the next page would be the login again.
- **A posted credential is capped before it is read.** The package decodes the credential, CBOR
  included, while validating the request, before any challenge is checked; on sign-in, before the
  visitor is anyone. `App\Http\Requests\Concerns\LimitsCredentialLength` refuses each decoded field
  past a length no authenticator approaches (`PasskeyCredentialLengthSeamTest`). The CBOR big
  numbers that length holds cost brick/math a fraction of a second with `bcmath` or `gmp` and
  seconds without either, which `openpne:check`'s web part warns of.
- **Adding one starts at the identity check**, whose grant names the registration challenge the
  check made (`PasskeyRegistrationBinding`), so the store spends it with a credential answering that
  challenge, and options no check made register nothing. The grant lasts two minutes; a browser
  prompt dismissed before anything was sent leaves it for another try.
- **Nothing asks the member to name one.** `RegisterMemberPasskey` names the row after where the
  passkey is kept, read from the credential's AAGUID, and drops a name the client posted; when the
  AAGUID is withheld or unknown the name stays empty and the screen calls that one "passkey".
- **Removing one revokes** the member's other sessions (a lost device is the usual reason). Adding
  the first one, for a member with no confirmed TOTP factor, revokes too: it changes what a password
  sign-in must prove, so a session opened on the password alone must not outlive it. Any other
  addition revokes nothing. Every registration and removal is mailed to the registered address, a registration with
  [a link that takes it back](#taking-back-a-registration).
- **The last passkey may be removed** where a password or an account elsewhere remains, so there is no lockout and no
  new recovery path; otherwise it stays ([Without a password](#without-a-password)).
- **Relying party = `APP_URL`'s host.** Moving a site to another domain orphans its passkeys:
  authenticators stop offering them, and while the rows stay a password sign-in still asks for one,
  so a recovery code, or an administrator removing the member's two-factor authentication, is the way
  back in; members need their recovery codes before the move. The opaque user handle is an HMAC under `fortify.passkeys.user_handle_secret`, which
  is `PASSKEYS_USER_HANDLE_SECRET`, or `APP_KEY` when that is unset; rotating it leaves existing
  passkeys valid.
- `credential_id` is stored at 512 characters under a binary collation on MySQL (base64url is
  case-sensitive). The WebAuthn maximum of 1023 bytes would not fit the index, so
  `RegisterMemberPasskey` refuses a longer id before the insert; real authenticators emit far
  shorter ones. Synced passkeys report a zero signature counter, so clone detection is nominal for
  them, and their security is that of the platform account they sync through, which is accepted;
  sign-in does not tell a synced passkey from a device-bound one.

### Taking back a registration

The mail about a newly registered passkey or authenticator app carries a link to cancel the
registration if the member does not recognize it. Start at
[`UndoableRegistrations`](../../app/Features/Member/UndoableRegistrations.php).

- **It works for seven days, once, without signing in**, and only the POST of its page changes anything, so a
  mail scanner's prefetch does not. The link and the factor commit together; the table holds a hash of the token.
- **It takes back that registration and every later one**, and never an earlier one. The page lists each with its time and
  the browser it was made from, since the member may have added one of them. The later ones' links lie in
  the same mailbox, so this gives whoever reads it nothing more. The link therefore still works
  when its own factor is already gone and a later one is held. An earlier one whose own link still works is named as staying.
- **What the account is left with is the mailbox**: every session is revoked, the recovery codes, the password,
  the OAuth grants and the owned AI accounts' tokens go, and the member sets a new password through a
  reset link. The undo link itself signs nobody in and sets no password. An earlier second factor is still asked for after the reset.
- **It ends with the address it was sent to.** `ReplaceMemberEmail` deletes the member's links, and the
  mail goes to the address read under the lock, not the one a queue would read later. A password reset leaves them.
- **The member is mailed that it was used** (`second-factor-undone`), and the security log records each removal with `via`
  `mail_link`.
- **An edited mail template keeps its wording**, so it carries the link only once `undo_url` is added to it.
- **Accepted:** for its seven days a new factor does not hold against whoever reads the member's mail, who can cancel it
  and then reset the password. An administrator's is no exception.

## Member re-authentication

A signed-in member proves who they are again before a sensitive change, on one of two paths that
`ReauthPurpose::grantSeconds()` picks per purpose; `MemberReauthSeamTest` keeps each purpose on one
path and the member password rule and a raw password check out of every other file.

- **The proof rides on the operation's request**: `App\Auth\Reauth\RequiresReauth`, a trait on the
  operation's FormRequest. The rest of this section is that path's, and the identity check's
  password method reuses it. Where the operation needs no other input, the identity check sends it
  (`ReauthPurpose::runsOnCheck()`; Classic's check page posts its form to the operation).
- **An operation on one target** (a passkey, an AI account) verifies the proof in its Action after
  locking the member, then the target: a target gone by then answers 404 (`ReauthTargetGone`)
  without comparing a code or spending a proof, and a deletion already started counts as gone.
- **The identity check issues a grant** that the save spends ([Grants](#grants)), so the form asks
  for one method at a time and the proof is spent with the write it was given for.

- **The proof is the account password** (for a member who has none, a sign-in at their provider:
  [Without a password](#without-a-password)), **plus the second factor when the member holds one**: with a
  confirmed TOTP factor, a current code or an unused recovery code; with passkeys alone, an unused
  recovery code.
- **A passkey stands in for both**, except for new recovery codes: a TOTP holder still gives a TOTP
  code whichever way they proved themselves, and a member without one proves with a passkey only,
  since the password alone would prove one factor.
- **A password that was sent is always the path taken**, so a passkey proof never excuses a wrong
  one and is left unspent.
- **A proof serves one purpose.** Each request names a `ReauthPurpose`, and what it proves opens no
  other.
- **Ordering is structural.** The validation rules check the password and only the *presence* of
  the second factor, whose value is checked after every rule passed, so a wrong password never
  marks a TOTP code used in Fortify's replay cache nor spends a recovery code.
- **A failed request does not flash the second factor.** A validation error writes the form's input
  to the session as old input, minus the names in the `dontFlash` list of `bootstrap/app.php`.
- **The verdict is taken on the locked row.** `VerifiesReauthProof` first refuses a login that no
  longer holds (`ReauthLogin::holds()`), so a logout that committed after the rules passed changes
  nothing, then re-checks the raw password against the member row read `FOR UPDATE`, spends a
  passkey proof, and compares the factor state with what the rules saw, failing closed on a
  difference. Both are compared: whether a second factor is held and whether it is TOTP, since each
  changes what the proof must contain.
- **A TOTP code is verified once per request**, since the replay cache refuses a second check. An
  operation that changes the factor itself, or acts on one target, verifies the proof inside the
  lock it mutates under; every other operation is verified by the seam before its controller runs.
- **Starting a TOTP set-up asks for the second factor too**, or a passkey holder's session and
  password alone would add a factor. The code a confirmation sends is the pending factor's own and
  never counts as the check's.
- **A verified proof moves the session to a new id** once its transaction commits, keeping the
  contents and the CSRF token so the member's other open tabs still submit (ASVS 5.0.0, 7.2.4). A
  failed proof, a rolled-back one and a request asked for nothing keep the id. With JavaScript on,
  a Classic step-up form posts once (`reauth-submit-once-classic.ts`): a second press is sent with
  the old id, handled after the first one's proof, and its answer is the one the browser follows.
  Accepted: leaving the page (back, reload) before the proof's answer arrives, or a request sent
  with the old id and answered after the proof, puts the old id back in use, which can sign the
  member out or keep the session under that id.
- **Every route that asks is throttled** per member, since the second factor is a six-digit code;
  `MemberReauthSeamTest` refuses a route without a limiter.

### Grants

`ReauthController` (the password method) and `ReauthPasskeyController` (the passkey method) issue
through `IssueReauthGrant`; a save's Action spends it with `ReauthGrants::claim()` inside its own
transaction.

- **Issued under the member row lock**, after the login still holds (`ReauthLogin::holds()`) and the
  purpose admits the member, and before the proof is verified on the locked row, so an ended login
  runs no WebAuthn verification and compares no code. The purpose's earlier unused grants are
  revoked: only the latest is live. The session moves to a new id once, after the commit.
- **Spent by a conditional `UPDATE`** that names the member, purpose, subject, login, factors and
  expiry, and the id both in the session and in the form, so a stale tab's form cannot spend the
  latest grant. It runs in the write's transaction: a failed write leaves the grant unused (a
  withdrawal's write is its start, so a purge failing after it does not), and two
  parallel saves serialise on the member row (on SQLite, on the repo's immediate transactions), so
  the second's update matches no row.
- **A purpose may bind its grant to what the check makes** (`ReauthPurpose::grantBinding()`). Under
  the same lock, before the proof is verified, the binding refuses a check whose page was drawn for
  an earlier state (`ReauthStale`: 409 to a script, the purpose's own page on Classic); after it, the
  binding names the grant's subject: what it wrote for the purpose, which the answer carries, or the
  OAuth consent request it compared ([mcp.md](mcp.md), "Signing in from a client").
- **Factors** are a keyed HMAC over the password hash, the confirmed TOTP secret and its
  confirmation time, and the passkey ids read with a locking read, so a change of password, TOTP or
  passkeys between the check and the save refuses the grant. A secret still being set up and the
  recovery codes are left out.
- **A refused save answers by why**: a grant this login already used on the same subject answers
  with what its save did, since the reply to that save may have been lost. An OAuth consent answers
  before any claim: a second answer no longer matches the session's request and gets the consent's
  restart page. An email change answers
  as the success it was while a live link to the same address stands; a password change says the
  password was changed, without comparing the one sent, which would answer password guesses without
  a check; a token issue says one was issued, since the token it minted is not kept to show again
  ([AI account access tokens](#ai-account-access-tokens)). The password change, token issue, set-up
  confirm and passkey registration routes take one request per session at a time, so a second press
  reads the session the first one left. The check by password or code does not
  (the passkey ceremony keeps its block): it moves the session to a new id, and a second check
  waiting on the first would load the deleted one. A withdrawal starts once per member, checked under the member lock before the
  claim: a second press after that finds this device signed out and says it is under way, and the identity
  check refuses the member, so one that stopped part way is finished from the admin panel. Anything else asks for the
  identity check again, except a set-up confirm sent after one succeeded, which leads where that
  one did and keeps the new recovery codes to be shown there. Modern keeps the input in the page; Classic starts over without it, and
  neither flashes it into the session, except the OAuth consent, which draws its request again at a
  fixed URL, Modern with the choice made on it.
- **The grant belongs to one login**, named by an identifier `SessionGuard::login()` writes and an id
  regeneration keeps. A logout (`EndReauthLogin`), or a login replacing another in the same session,
  revokes that login's unused grants and writes a `reauth_endings` row that the issue, the claim and
  `VerifiesReauthProof` read with a locking read; the row outlives the login's absolute lifetime plus
  the longest grant, and a login past its absolute lifetime is refused before the row could be
  pruned; every login stamps its sign-in time, and a guard without `absolute_lifetime` is judged by
  the member session's. A session signed in before logins carried an identifier signs in again at
  the identity check, and at an operation that asks for a proof before any rule compares the password.
- **The passkey ceremony for a grant** keeps its options in `ReauthPasskeyController::GRANT_SLOT`,
  the proof's in `OPTIONS_SLOT`, both versioned and carrying the subject, the member and the login
  that began it; the verify request takes the slot whose challenge the assertion answers, and a slot
  from a login since replaced in the session answers for nothing. Before the assertion is verified, a
  ceremony signs in again when the login carries no identifier, and one for a purpose whose check
  runs the operation is answered as gone when its target went after the options.
- **Limiters**: the identity check counts on `member-reauth`; the saves count on limiters of their
  own (`member-credential-write`, `email-change`, `ai-manage`), so one change does not spend the step-up
  budget twice.

### The passkey proof

`ReauthPasskeyController` runs the ceremony on routes of its own, not the package's confirmation
route, which stamps the framework-wide `auth.password_confirmed_at` and would open every operation
at once.

- **The purpose is fixed when the challenge is issued**, stored beside it in a session key the login
  ceremony never writes; the verify request cannot name another.
- **A verified assertion leaves a proof in the session** (`PasskeyProof`), accepted for that member,
  login and purpose for a short while, as long as that login has no `reauth_endings` row, and for the
  target of a purpose that takes one; `VerifiesReauthProof` spends it, after the target was found. A
  purpose may bind it to more (`ReauthPurpose::binding()`): the admin panel's entry binds the role
  generation and the password hash.
- **A proof opens one request.** The session is not locked, so parallel requests read the same
  proof; the one whose `Cache::add` of the nonce succeeds passes. The challenge is spent the same
  way, since a request that began before the verify can save its stale session back over the pulled
  slot. Both rely on a cache store shared by every process serving the site (`database`, the
  default, is one; `array` is not). Unlike a grant's claim, spending a proof is not undone when the
  operation's transaction rolls back: the session slot stays cleared, and the nonce stays added
  unless the store is `database` on the same connection.
- A proof is not tied to the passkey that made it: removing that passkey from another session
  revokes this session, and the proof with it.

Accepted residual: someone who knows the device PIN of a member's unlocked device passes a passkey
step-up. The notices mailed on a credential change are the compensation.

### The code budget

The route limiters bound each group of routes separately, so `ReauthCodeBudget` bounds how many TOTP
codes one member's step-ups compare in all, whichever operation asks.

- **A hundred wrong codes with no right one between them pause the codes** until a day after the
  first of them: a step-up then refuses every TOTP code unseen and mails the member once. The figure borrows the upper bound NIST
  SP 800-63B-4 (Sec. 3.2.2) sets for consecutive failures, but this is not that control: the pause
  lifts by itself, and the sign-in challenge, which checks the same secret, counts apart. With a
  window of one step either side (three valid codes), a hundred guesses succeed about three times in
  ten thousand (RFC 4226, Sec. 6).
- **Only a code about to be compared counts.** A wrong password is refused by the rules first, so a
  session holder who does not know the password cannot pause anything; a recovery code and a passkey
  proof are not guessable and still work during a pause, except for new recovery codes.
- **The count is taken before the comparison and outside the transaction** the verdict runs in: the
  database cache store shares the default connection, so a count taken inside would roll back with
  every wrong code. A right code resets it once the verifying transaction has committed.
- **The counts are the cache's own atomic increment** (`AtomicCounter`), not the framework's rate limiter, whose
  first-hit correction can write a counter back to 1 over hits made in parallel (measured on MySQL)
  and would undo the pause.
- Parallel requests holding one passkey proof for new recovery codes each count before the proof
  picks its winner, so the losers count a code never compared. Only the member's own passkey gets
  that far.

Accepted cost: whoever holds a session and the password can keep the codes paused, and a member with
neither a passkey nor a recovery code then waits it out.

### The sign-in code budget

`LoginCodeBudget` bounds the TOTP codes the sign-in challenge compares for one member, with the same
figures and the same counter as the step-ups' [code budget](#the-code-budget): after a hundred wrong
codes with no right one between them, the challenge refuses every TOTP code unseen until a day after
the first of them, mails the member once and logs `mfa.login_codes_paused`. A mail that cannot be handed over
changes nothing about the refusal and is tried again at a later one, at most once a minute. Codes refused after that are not logged one
by one.

- **A pause never leaves a member without a way in for good.** A recovery code and a passkey sign in
  during it, sessions already signed in go on, and it lifts by itself. An administrator who removes
  the member's second factors, or `openpne:member:disable-mfa`, ends it at once; the count is named
  by the secret, so setting the app up again starts a new one.
- **It counts apart from the step-ups**, so attempts at the sign-in page do not keep a signed-in
  member from changing the password. A right code at a step-up clears both counts.
- **A password reset does not lift it**, since the second factor also guards against whoever reads
  the member's mail. It does stop anyone who knew only the old password from adding to the count.
- **The code is compared on the locked member row**, after the challenge is checked there again, so a
  factor removed or a login revoked meanwhile completes nothing, and one code is accepted once.

Accepted cost: whoever knows the password can keep the codes paused until it is changed, and a member
with no recovery code, passkey or signed-in session then waits up to a day after changing it, or asks
an administrator.

## Signing in through an access proxy

With `openpne.proxy_sign_in` set (`.env` only, since whoever sets it can be anyone),
[`SignInThroughProxy`](../../app/Http/Middleware/SignInThroughProxy.php) keeps the login in step with the
person an access proxy in front of the site vouches for.

- **Only the signed header counts** ([`ProxyAssertion`](../../app/Auth/ProxySignIn/ProxyAssertion.php)): an
  RSA or EC signature by a key the proxy publishes, the issuer, the audience and an expiry. The audience is
  what keeps a token the same proxy made for another site out. A header with the bare address is never read.
- **The keys are cached for an hour** ([`PublishedKeys`](../../app/Auth/SignedToken/PublishedKeys.php)) and read again for
  a key id not held, at most once in ten seconds, since anyone who reaches the server can name one. The other
  requests that meet a new key wait for that reading, up to three seconds. While the keys cannot be read, the
  ones held serve for a day. Without them nobody can be told from anybody: a request of a login in use is
  answered 503 and the login stays. They are read over https alone, from
  whatever address the setting names ([outbound-http.md](outbound-http.md#addresses-the-operator-chose)).
- **The member is the one with the address**, on each sign-in; no other link between the two is stored. Only the
  case of ASCII letters and the punycode of the domain may differ, as MySQL also finds a member by an address
  that looks alike ([text-comparison.md](text-comparison.md#identifiers)), and no password is typed here. An
  address given to another person at the proxy is therefore the member's to them as well.
- **A login belongs to the person it was begun or first seen under** (a digest in the session). When the proxy
  names another, the login ends as by a logout, and each sign-in makes the pages in the browser's history
  unreadable, so a shared browser never shows one person's pages to the next. Where it names nobody, the request
  is a guest's and the login waits: a session cookie alone opens nothing past the proxy, and a path let past it
  ends nothing. A password login under an address that no member has stays.
- **Signing in happens on a page request only**, as the requests a page makes at once would each begin a login.
  What is posted after the login has run out is therefore refused, and the next page says so.
- **A forgotten password** is set anew by a guest, which the proxy lets nobody be: the pages for it take
  everyone for one, while the login goes on. As the login page is never seen, the identity check links to them.
- **While nothing can be written**, the member reads each page as themselves and no login begins.
- **What it does not stand for**: an identity check, and the admin panel's entry, since nobody typed anything
  just now. A member's second factor is not asked for: the proxy took the place of the whole sign-in.
- **A stopped member is not signed in**, but revoking sessions lasts only until the next page.
- **Registration**: where anyone may register, `/register` leads to the form a mailed link would open, as the
  proxy has shown whose address it is.
- **A logout goes on to the proxy's**, or the next page would sign the member in again.
- `/mcp` and the OAuth token endpoint have no session and are not touched by any of this.

## Signing in through an identity provider

The providers in `openpne.sign_in_providers` (`.env` only, since whoever names one can be anyone) sign members in by
the authorization code flow of OpenID Connect ([`ProviderClient`](../../app/Auth/External/ProviderClient.php)), as a
confidential client with PKCE.

- **An answer counts only in the browser that asked**
  ([`Attempt`](../../app/Auth/External/Attempt.php)): `state`, `nonce` and the verifier are in the session for 15
  minutes, for five tabs at the most, and are spent by the first answer. An `iss` in the answer has to be the provider's.
- **The token has to hold** ([`SignedToken`](../../app/Auth/SignedToken/SignedToken.php), which the access proxy's
  goes through as well): the signature, by a published key or, as LINE does it, by the client's secret; the issuer,
  the audience, an expiry and the nonce.
- **The account is known by the issuer and `sub`**, as a digest, since some databases would take two that differ in
  case for one. A member has one account of each provider, and an account belongs to one member.
- **An account nobody connected signs nobody in.** The page does not offer to connect it after the next sign-in:
  on a shared computer that can be somebody else's. It is connected from the settings, after an identity check, and
  what comes back is taken under the same login alone.
- **`owns_addresses`** connects an account at its first sign-in to the member with its confirmed address, compared as at the
  access proxy. An address that goes to somebody else later comes with another account, and does not open the
  member's while theirs is connected. After a disconnection or a new password the address connects one again, so there the provider is
  what keeps others out, as the mailbox does for a forgotten password; the texts for the member say so. Of Google's addresses only those Google itself answers for count.
- **The second factor is asked for** as after a password. The notices about a wrong one name the
  provider and not the password, and are counted apart from the password's.
- **What it does not stand for**: an identity check, except as in [Without a password](#without-a-password), and by itself
  the admin panel's entry. With a second factor given after it, it opens the panel as a password with one does.
- **Every new password disconnects the accounts** (`PasswordHelpers::settle()`; a first one keeps the account it was
  confirmed with), as does taking back a registration:
  the notices about a sign-in that was not the member's tell them to change the password, and that has to be enough.
- **Disconnecting one** ends the member's other sessions, since it may have been what they were begun with.
- Signing out here does not sign out at the provider, and an account stopped there keeps the sessions it has here, except as in
  [Accounts stopped at the provider](#accounts-stopped-at-the-provider).

### Without a password

A member may have no password at all, having registered with an account elsewhere.

- **Registering is open to whom it was open before**
  ([`ExternalRegistration`](../../app/Features/Auth/ExternalRegistration.php)): the registration mode, a registration
  link or an invite link decides, and the account only stands in the form where the password was. It is held in the
  session for an hour, for the one form the person left for the provider, and used only by a form drawn with it.
- **An address the provider confirmed** (`email_verified`, or one it owns) needs no mail. One with an administrator's
  invitation waiting does, unless the provider owns it: the invitation is for whoever reads the mailbox now. An address
  that is a member's registers nobody and connects nothing, whichever form the person came from; they are told to sign in
  and connect the account. A personal invitation is left as it is, and the person is sent to its link.
- **The account stands for the password at an identity check, and for nothing more**
  ([`ExternalProof`](../../app/Auth/Reauth/ExternalProof.php)): the second factor is asked for beside it, and a member
  with a password is never offered it. The provider is asked with `max_age=0`, and the answer counts only for the
  connected account and with an `auth_time` after the member left (60 seconds are allowed for clocks). A provider that
  leaves `auth_time` out may have asked nothing of whoever sits at the browser, so its answer is refused, and the member is
  told of a passkey or, as they cannot add one now, of the way for a forgotten password.
- **What it leaves in the session** is bound as a passkey's proof is, serves one request, and lapses after five
  minutes. It is spent after everything else was verified, so a mistyped code does not send the member back there.
  Coming back does nothing by itself: the member still presses the button of the page they left.
- **The last way in stays** ([`WaysIn`](../../app/Auth/WaysIn.php)): the only usable account of a member with neither
  password nor passkey is not disconnected, nor is the last passkey of one with neither password nor account removed.
  Both are judged again under the member's lock.

### Members by signing in

A provider with `registers` makes a member of whoever signs in there and is none yet
([`ExternalRegistration::enrol()`](../../app/Features/Auth/ExternalRegistration.php)).

- **The operator vouches for the domain, the provider for the address.** `registers` counts only beside `owns_addresses`, and
  is a list of whole domains or `*`. A list with anything else in it registers nobody, rather than fewer than was meant. At Google,
  where anyone has an account, the organization (`hd`) has to be listed, whatever the address.
- **It is a source of its own** (`RegistrationTokenSource::Provider`), which every registration mode but `closed` admits: the
  operator has invited everyone there. An invitation waiting for the address is used when the mode still allows
  it, so that who invited the member is kept and an invited administrator becomes one.
- **The form is passed over** by sending it as it would be drawn, so whatever it refuses is shown in the form, with the name filled in.
- **A member is known by the account or the address**, and one whose login was rejected is told so. One with neither there
  cannot be told from a newcomer and gets a second membership; `openpne:check` counts them, as the operator is who can
  see to it before. A deleted member's account is a newcomer's, as nothing of a deleted member is kept.
- **The scope `profile`**, for the name, is asked for only by a provider that registers.

### External sign-in only

`openpne.external_sign_in_only` ([`ExternalSignInOnly`](../../app/Auth/External/ExternalSignInOnly.php)) leaves the providers
as the only way in. It is not in force while none of them can be used.

- **Every route that takes, sets or recovers a password is closed** (`EnsurePasswordSignIn`), and so is the passkey as a first
  step. A second step whose first was a password, begun before the setting, goes no further. The passwords are kept and work
  again when the setting goes.
- **The second factor is still asked for.** Whether the provider asked for one is not looked at.
- **An identity check goes by the account**, also for a member with a password, whose password then proves nothing. A member with a
  password and no account that signs them in still gives the password: they are signed in since before the setting, and could not connect an account otherwise.
- **The last account stays**, whatever password or passkey the member has.
- **Taking back a registration** disconnects the accounts that the member's address connects again
  (`ExternalAccounts::replaceable()`), since a stranger may have connected one, and leaves the others, without which the member
  would be shut out. They are sent to the login page and not to a new password.
- **An account made anew at the provider** has another `sub`, and the address does not open the member's while the old one is
  connected. An administrator disconnects it (`DisconnectAccountsByAdministrator`), which ends the member's sessions. That is offered for a
  member with an address, and takes only the accounts of providers that own theirs, as nothing else would let the member in again.
- **The texts** in the mails, notices and guides leave out the password, and tell a member who sees a sign-in that was not theirs to secure
  the account at the provider and to log out the other devices.

### Accounts stopped at the provider

With `signs_out_stopped` the site asks a provider again after each account it signed in
([`AccountWatch`](../../app/Auth/External/AccountWatch.php)), by renewing the refresh token of the last sign-in.

- **Asked, not told.** OpenID Connect's Back-Channel Logout tells a site when a session ends there, which is another matter: Keycloak
  sends nothing when an account is disabled or deleted. It also has to reach the site from the provider.
- **When.** A member's own request asks when the last answer is ten minutes old, before it is served, web or MCP. Those who are away
  are asked after by other people's requests, once those are answered, each about hourly; that also keeps a token
  alive that the provider lets lapse unused. A site of many thousands takes longer to come round to everyone.
- **What counts as stopped** is the provider's own word: `invalid_grant` and the errors by which it asks for the person themselves. No
  answer, a server's error or a refused client (`external_account.unasked` in the log) ends nothing, and the provider is left alone for a minute.
- **What ends** is every login of the member, by whichever way it began, and the pushes. The AI connections wait
  (`TokenActorEligibility`) until the member signs in again, by any way that is open to them. It is no ban: the provider may give
  the same answer to someone who only has to sign in there again, and then nothing here has to be undone.
- **One request asks at a time**, as a provider may take each token once. An answer changes the account only while it holds the token
  that was sent, so one that comes after a new sign-in ends nothing.
- **Where the provider takes each token once**, an answer that is lost leaves the site with a spent one, and the next asking logs the member
  out. It cannot be told from a stopped account. A copy of the database spends the tokens of the original in the same way.
- **While the database takes no write** nobody is asked after, since what the provider answered could not be kept.
- **An administrator who disconnects** a stopped account ends the AI connections for good, as what held them back is gone.
- **Two names with one issuer** are not asked, as a token is good only for the client it was given to.
- **An account from before the setting** has no token. Its member is logged out once, or a login of up to 400 days would never be asked after.
- **Where a sign-in brings no token**, the person is sent to the provider once more, to agree to it (`prompt=consent`); Google gives one only then. One that
  runs out within a day belongs to the session there and is not kept: it would end while the member is away. A member it brings none for even so is
  signed in and not asked after, and `openpne:check` counts them, as it does whoever registered by the form where sessions are in cookies, which have no room for one.
- **The token is encrypted** under `APP_KEY` and never leaves for the browser. Its use needs the client's secret, and it
  is good for what was asked: who the person is. It goes with the account, or once the setting is gone.

## Sign-in notices

Two mails tell a member that someone else holds their password, so that they can put that person out:

- **A sign-in from a browser they had not signed in from** (`new-browser-login`), whichever way it was
  proved. The sign-in that completes a registration is not told, nor the one that follows a password reset
  in the same browser.
- **The right password and then a failed second step**, from such a browser (`second-step-failed`), at
  most once in 24 hours for a member. A failed code says more than a new browser does, since
  only the password's holder gets that far. Someone who stops at the second step without trying
  anything is not told of: nothing marks the end of that attempt.

This is OWASP ASVS 5.0's 6.3.5. A browser is told by a cookie ([sessions.md](sessions.md#known-browsers)),
not by its user agent, which anyone can copy, nor by address or place, which change on a phone. The
mail names the time and the device, as the user agent gives it, and asks for one thing first: a password
change, which signs every other device out and makes each of their browsers unknown again.

- **A member cannot turn them off**, since an intruder would do so first. A browser that drops its cookies is
  told of at every sign-in.
- **After an upgrade from OpenPNE 3**, or from a version without the record, a member's first sign-in is
  told, as no browser is known yet. Skipping it would leave an account whose password had already leaked open without
  a word. So the mails say only that no record of an earlier sign-in was found, not that there was none, and that
  this also happens with the browser a member always uses.
- **A password reset** is mailed itself, with the time and device, so the sign-in after it is not. That
  counts for the one member and session, until the next revocation, and not when that mail failed. The browser is
  not known before the sign-in, so a failed second step in between is still told.
- **The language is the member's, or the site's**, never the signing-in browser's, which may be an intruder's.
- **Nothing here stops a sign-in** ([`RecordKnownBrowser`](../../app/Listeners/Auth/RecordKnownBrowser.php)).
  When the record cannot be read the member is told, and when the mail cannot be handed over, or fails for good later, the browser
  is unknown again, so the next sign-in from it is told.
- **A member no mail reaches** is told by a row in the notifications instead, which asks for the same
  ([notifications.md](notifications.md#gating-flow)).
- **At most ten mails a day** go to a member about new browsers, or whoever holds the password could fill
  their mailbox; a new password starts the count anew. A browser past the limit stays unknown and so still owed; the security log has every sign-in.
- **The mails go to the address held at the time**, not the one a queue would read later, as does the one
  about a changed password.
- **Accepted:** whoever also reads the member's mail can hide the notice, and a sign-in by someone else
  on a computer the member has used is not told.

## AI account access tokens

Issuing an AI account's MCP token ([mcp.md](mcp.md)) spends a grant whose subject is that account
([Grants](#grants)); revoking one asks for nothing, since it only takes access away. Approving an OAuth
consent spends a grant whose subject is the consent request ([mcp.md](mcp.md), "Signing in from a
client"): an OAuth grant is a credential like a minted token, and a signed-in session alone does not
make one. The raw token goes out in the answer that mints it, which is sent `no-store`: Modern asks
for it as JSON and holds it in the page's state, and Classic draws the page in that answer instead
of redirecting. Neither the session nor Inertia's page props carry it, since the one is saved to its
store and the other to the browser's history. A password change or
reset ends every OAuth grant of the member in the transaction that writes the new password
([`ChangeMemberPassword`](../../app/Features/Member/Actions/ChangeMemberPassword.php)), which also
ends the member's other sessions.

## Registration links

A person joins by opening a registration link (`/register/{token}`); an AI account and a member an
upgrade imports are created without one. `IssueRegistrationToken` writes every link
(`RegistrationTokenWritersTest`), and `registration_tokens` holds only a hash. A mailed link's raw
token also passes through [the queue](#mailed-links-in-the-queue). Which source a
`registration_mode` admits is `RegistrationMode::allows()`.

- **The mode is asked again** when the link is opened and when it is completed, so a link outlives
  neither a tightened mode nor its lifetime. Completion reads the mode under a shared lock in the
  transaction that creates the member, so a mode change commits wholly before or after the
  registration.
- **One link per address, used once.** A newer link replaces the older one whoever issued either, and
  completing the registration deletes it in the transaction that creates the member. An administrator
  can revoke a live link from the invite page, except one for an address with a live administrator
  invite ([administrators.md](administrators.md#inviting-an-administrator)).
- **Why the address is believed.** Mailed links show the registrant reads that mailbox. The links
  `openpne:member:invite` and `openpne:admin:invite` print are vouched for by the operator who ran
  the command, as for an administrator they create. Only those commands may print one
  (`RegistrationLinkPrintersTest`): an administrator handed the link could register any address. A
  member carries no mark of which link it used (`email_verified_at` is unused), and the security log
  records only that a link was printed. A link is issued only for an address `NewEmailAddress`
  accepts ([identifiers](text-comparison.md#identifiers)), so the mailbox that opened it is the one
  sign-in and the password reset then reach.
- **What a wrong address costs.** The password reset goes to the registered address, so a member
  registered under a mailbox they cannot read cannot recover by mail, and whoever reads it can take
  the account over unless a second factor guards it. Changing the address (`RequestEmailChange`)
  repairs it unless someone reading the wrong mailbox cancels first: the change waits for the new
  address to confirm, and until then a link mailed to the current one cancels it.
- **Who invited a member** is `members.inviter_id`, written for a member's mailed invitation and an
  invite link, or carried from OpenPNE 3, and shown to administrators only. It is no foreign key, so it
  outlives the inviter.

### Invite links

A member may make a link (`/invite/{token}`, `invite_links`) and pass it on themselves, to a group
chat for instance. It is not a registration link: it opens the same address form as open
registration, behind the same bot filter, CAPTCHA and `register-email` limiter, and the registration
link still goes by mail to the address given.

- **While a link works, the site is open to whoever holds it.** The member chooses how long it lasts
  and how many may register through it. It lasts a week and has no limit on people unless they choose
  otherwise: a link is mostly for a group that already exists, and the expiry, the stop button and
  the administrators' list bound one that leaks.
- **No friendship follows**, unlike a mailed invitation. The member picked an address there; a link
  can be passed on to anyone, who would then read the member's friends-only posts.
- **The member who made it is named neither on the page nor in the mail**, since a stranger may have
  found it.
- **The token is stored as it is**, so that the member can copy the link again. What it gives away is
  the address form, and only while `registration_mode` lets members invite.
- **A personal invitation is kept.** Whoever holds a link can enter any address on it. If a member, an
  administrator or an operator has a live invitation out to that address, it is mailed again with a new
  token and stays theirs, so it ends neither with the link nor with its limit.
- **When it stops.** Stopping one deletes the row, and the registrations begun through it go along. A
  link whose maker is banned or withdrawing admits nobody, mailed registrations included. Expiry only
  closes the form: a registration link mailed before it keeps its own lifetime, so the row is pruned
  that much later.
- **People are counted at completion**, under the link's row lock, in the transaction that creates the
  member. Asking for a mail uses nothing up, so more people than the limit may be mailed, and the
  later ones are told the link is no longer valid.

### Registering without an address

An invite link of a second kind (`invite_links.without_email`) registers whoever opens it with a login ID
and a password, on the page of the link itself. Members may make one where `register_without_email` is on, and wherever
the site sends no mail ([`SiteMail::optionalForMembers()`](../../app/Support/SiteMail.php)). It is never open registration:
an address is what the filters against mass registration rest on, so here someone inside vouches for the person.

- **It lasts a day and serves one person unless the maker chooses more**, up to a limit: unlike the other kind, there is no
  mailbox between the link and the account. A link for one names its maker and makes the two friends, as a mailed invitation does,
  and the maker is told in the notifications who came. Making a link takes no identity check, so any change of the password ends those that wait,
  and so does an administrator who stops the maker's login.
- **The login ID** ([`NewLoginId`](../../app/Rules/NewLoginId.php)) holds no `@`, so that a login ID and an address are told apart by
  what was typed. It may not be one a stored address without `@` or a live administrator invite uses. Only the member, their
  [helpers](#a-helper) and administrators see it. The registration page does tell whether one is taken, to someone who holds a live link.
- **The seat is taken under the capacity lock** with the live registration links counted
  ([capacity.md](capacity.md#where-a-seat-is-taken)).
- **An administrator invited by a login ID** (`openpne:admin:invite hanako`) gets a registration link as for an address. The
  ID takes the address's place in `registration_tokens` and `admin_role_invites`, and no mail is sent to it.

### A forgotten password without mail

A member is reached by mail when they have an address and the site sends mail. The others have three ways
to a new password ([`PasswordHelp`](../../app/Features/PasswordHelp/PasswordHelp.php)):

- **Their password reset code**, 80 random bits shown once: at registration, and when they make a new one in the settings after an
  identity check. It is stored as a hash, works once, and the reset shows the next one. It goes on working after
  an address is added. Any other change of the password ends it, since whoever knew the old password may have made it; the settings say
  so before the change and then lead anyone no mail reaches to a new one. [Taking back a registration](#taking-back-a-registration) ends it as well. A new code takes the place of the old and is told in the notifications.
- **A helper**, a friend they chose before ([below](#a-helper)).
- **A page the operator prints** with `openpne:member:password-page`, once, for 24 hours. A newer page and any change of the password
  end it (`password_pages`). The command says whose account it is, and the history of operations keeps that it ran.

All change the password through `ChangeMemberPassword`, as a [reset link](#password-reset-links) does, so every session ends, and
all leave the second factors. An address or login ID that does not exist gets the answer a wrong code gets.

The panel names the command to no administrator and has no counterpart: whoever holds the page can sign in as the member, and an
administrator must not be able to.

A member with neither a code nor a helper is asked on the home page to prepare one, and `openpne:check` counts them.

### A helper

A member no mail reaches can choose friends who may let them set a new password
([`PasswordHelpers`](../../app/Features/PasswordHelp/PasswordHelpers.php), `password_helpers`). An administrator cannot, since their
helper would hold the site too. A person who registers by a link for one person can ask its maker on the same page.
Asking and removing take an [identity check](#member-re-authentication), and the helper has to agree. Each is
told in the notifications what the other did. The help ends with the friendship and with a block, of which nobody is told, and
with any change of the password that is not a helper's, since whoever knew the old password may have chosen them. It is asked for
again when a password is set. A helper sees the login ID of the member, or the address without one.

1. The person who cannot sign in gives their login ID, and their page shows six digits for 15 minutes (`password_help_requests`). A
   name nobody has, or one without a helper, gets the same page, and nothing is stored for it. The page repeats the name, since nobody else
   can say that it was mistyped.
2. They read the digits to the helper, who enters them after an identity check of their own. The proof is bound to that member and those digits.
3. With no device signed in, the new password can be set at once, on the page that showed the digits, for 24 hours. While one is, every
   page there asks and it takes 24 hours, or "It is me" pressed there. This is asked again when the page is opened and when the password is set, as a device may have signed in since; the 24 hours then begin at that moment. "Not me, stop it" ends every request that waits. Where the session driver cannot
   list devices, it always takes the 24 hours.

A helper could do all this for themselves, so for seven days after it the ways into the account **hold**: no second factor or
passkey added, no address change, no new code, no new or removed helper, no help given to
others, no deletion of an AI account, no administrator's role and no withdrawal (`ReauthPurpose::admits()`, `GrantAdministrator`). The code the member had goes on
working for those seven days and no longer, so with it they take the account back. Using the code, or the operator's page, ends the hold
and the help. A password changed from inside ends neither the hold nor the code during it.

Any change of the password stops the requests that wait, both the member's own and those they confirmed as a helper. So does an administrator
who stops the login of either, and lifting that brings none back.

What this does not cover:

- Someone in a hold can still end a friendship, and the help with it, as the member does to be rid of a helper.
- Whoever is signed in as the member on a device can press "Stop" as well. The way left is the code or the operator's page.
- A helper who misuses it when no device is signed in is not stopped, only undone: by the code within seven days, or by the operator's page.
- The code that goes on working may be one that somebody who knew the old password had made. The member is shown when it was made, and
  the operator's page ends it.
- A second factor that an intruder added before stays, as after every reset.

## Password reset links

`password_reset_tokens` holds one link per address, as a hash. `ChangeMemberPassword` takes either the
signed-in session or a `PasswordResetLink`, which it spends in the transaction that writes the
password: the member's row is locked first, then the link is deleted by its address and hash, so a
link used, replaced or withdrawn since it was read changes nothing, and a failed write keeps it. What
follows the commit (the alert mail, the security log) can fail without giving the link back.

## Mailed links in the queue

A notification that carries a link's raw token (registration, password reset, an email change's
confirm and cancel links, and the one that takes back a second factor) implements `ShouldBeEncrypted`, so `jobs` and `failed_jobs` hold it encrypted
under `APP_KEY` (`QueuedLinkNotificationTest`). A job still waiting when `APP_KEY` is replaced, with the
old one not in `APP_PREVIOUS_KEYS`, fails, and the link has to be requested again. The mailer keeps
what it is given: under `MAIL_MAILER=log` the link is in the application log.

## Replacing the site's keys

`openpne:replace-keys` is for the day `.env`, a backup or the server got into other hands. `key:generate` alone does not do: it
leaves every second factor unreadable, so those members cannot sign in, and every token and invite link working.

- **What is replaced**: `APP_KEY`, the OAuth pair in `storage/`, the VAPID pair, `OPENPNE_LIVE_SECRET` and the captcha key, each where the
  site has one. Passwords of other services are named, as only their issuers can change them.
- **What ends** (`EndEveryWayIn`): every session, token, connection, push subscription, invitation, administrator invite, reset link and address change, and requests to
  a password helper. The answer to "which of these got out?" is seldom known that day, so there is no choice to make.
- **What stays**: passwords, second factors and the reset codes members wrote down. If the database got out as well, whoever has it and the old key
  can read the authenticator secrets, so the command says how many members should set theirs up again.
- **Order.** The old key goes to `APP_PREVIOUS_KEYS` in the same write as the new one, the encrypted rows (`EncryptedRows`) are written again, and only then the old one
  leaves `.env`. A run killed anywhere leaves a site that reads all it holds, in maintenance mode, and the next run finishes it.
- **A column that begins to be encrypted joins `EncryptedRows::COLUMNS`** (`ReplaceKeysCommandTest` for the casts).
- **One at a time**, under the lock of `openpne:setup`, held while the question waits: of two runs, each would write rows under a key the other throws away.
- **It refuses before anything changes** where another account owns `.env` or the OAuth pair (a file written anew would be closed to the site), where a variable of the
  process gives one of the names (it would win over the file), or where a line of `.env` does not read back. What only the web server's environment gives, it cannot see.
- **A queue outside the database** (Redis, SQS) is not written again; the command says when work waits there.

## Password policy

The policy is `Password::defaults()` in `AppServiceProvider`, and every path that accepts a password
validates through `Password::default()`.

- **Minimum 8 characters**, which meets ASVS 5.0 V6.2.1 (level 1). NIST SP 800-63B-4 §3.1.1.2
  requires 15 for single-factor password authentication; this deviates knowingly, since for an SNS
  of invited casual users a 15-character floor drives lockouts and support load out of proportion
  to its benefit.
- **Maximum 72 bytes**, not characters: bcrypt reads nothing past its 72nd input byte, so two longer
  secrets sharing a 72-byte prefix would verify as the same password (`App\Rules\MaxBytes`; the
  framework `max:` counts characters).
- **No composition rules**: NIST SP 800-63B-4 says verifiers SHALL NOT impose them.
- **A commonly-used-password blocklist** (NIST SP 800-63B-4 §3.1.1.2 SHALL, ASVS 5.0 6.2.4), checked
  against a bundled offline list, never fetched at build or in CI
  ([`resources/data/README.md`](../../resources/data/README.md), `App\Rules\NotCommonPassword`).
- **Context words** (ASVS 5.0 6.2.4): `App\Rules\NotContextWord` refuses a password containing a
  subtoken of the site name, the member's name or their address's local part, and skips what it cannot resolve (no
  schema mid-install) rather than block. Accepted: a member whose name is a common word cannot embed
  it.

`OPENPNE_PASSWORD_BLOCKLIST` turns off only the last two.

Login response time does not reveal whether an account exists: a credential rejection that skips
hash verification burns an equivalent bcrypt first (ASVS 5.0 V6.3.8, `AuthenticateMember`). Known
residual: an account imported from OpenPNE 3 that has not signed in yet verifies at the import-time
wrap cost (`PasswordWrap`, lower than the default). Fortify pads every failed password login to
`auth.timebox_duration` (200 ms by default), which hides the difference wherever a default-cost
bcrypt fits inside it; on a slower host a fast wrong-password answer still identifies a
still-wrapped imported account, revealing that it exists and has not signed in since the upgrade.
A slow answer stays ambiguous, and the signal disappears on the account's first sign-in. A request for
a password reset hashes whether or not the address has an account
([`EvenPasswordBroker`](../../app/Auth/EvenPasswordBroker.php)).

## Rate limits on member requests

Member writes that post content or trigger mail, the keystroke-driven endpoints a compose form calls,
the reactor list and the search screens carry named per-minute limiters (`AppServiceProvider`),
attached per route and pinned by `WriteThrottleRoutesTest`. Each has a per-member limb and a looser
per-IP limb that bounds multi-account abuse from one address. The named limiters by IP,
the sign-in and MCP ones included, count an IPv6 client by its /64
([`ThrottleAddress`](../../app/Support/ThrottleAddress.php)); the security log keeps the full address.

The defaults are deliberately loose; every throttled request logs `throttle.hit`
to the security log ([logging](logging.md)) to tune them by. The `OPENPNE_THROTTLE_*` overrides
(`0` disables a limb) exist for shared-NAT and proxy deployments where the per-IP limb should be
relaxed. A guest has no member id, so a guest's search counts the client IP in both limbs: behind a
shared address both are raised, and without trusted-proxy configuration every guest shares one
address.

Friend, join and admin-transfer requests to the same member, group or nominee are also capped per
24 hours (`OPENPNE_THROTTLE_REQUEST_REPEAT`), counted when a request is created rather than per route;
a refusal there is not a `throttle.hit`.

The MCP tools are not routes of their own, so each counts its call itself, in the per-member limb of the screens' limiter
([mcp.md](mcp.md#rate-limits)).

## A page drawn for another member

A browser holds one session and any number of tabs. A tab left open by one member still shows that
member's screen after they sign out and another member signs in, and the browser sends the new
session with whatever is pressed there: the CSRF check passes, as the request is the site's own, and
what was written on the first member's screen would be stored as the second member's.

So a page names the member it was drawn for in every request that changes something, and
[`RefusePageOfAnotherMember`](../../app/Http/Middleware/RefusePageOfAnotherMember.php), on every
`POST`, `PUT`, `PATCH` and `DELETE` of the `web` group, answers 409 when that is not the member signed
in. Nothing is stored and nobody is signed out.

- **Modern and the admin panel** take the name from the shared prop `pageMember` of the page on
  screen, not from the document: signing out and in loads no new document, and a page taken back out
  of the history is the one drawn then ([`lib/page-member.ts`](../../resources/js/lib/page-member.ts)).
  It goes out as the `X-Page-Member` header in two places: a handler on Inertia's HTTP client, for
  every visit and form, and `xsrfHeader()`, which every `fetch` that writes already calls. The 409
  comes back as no Inertia page, so the screen stays with what was written on it and the dialog of
  [`http-error-dialog.tsx`](../../resources/js/components/http-error-dialog.tsx) says to reload. An answer that
  redraws the page in place for another member loads the document again, as what was typed would stay on it.
- **A Blade page** names it in each form: `@csrf` prints a hidden `_page_member` beside the token
  (`AppServiceProvider`), which also covers a script that sends a form's own fields. The Classic
  layout carries `<meta name="page-member">` for the scripts that build their own request. The
  middleware takes the field out of the input, so no action meets it. The answer is the Classic error
  page, or JSON with the message for a script.
- **Only a mismatch is refused.** A request that names nobody is served as it always was: a page
  loaded before an update that brought this, a guest's page (the login form names nobody, and with
  nobody signed in a named request is a guest's), a form the browser sends by itself from a React
  page (the panel's entry, the member CSV, an identity check and the consent screen, each bound to the
  sign-in by its own proof or token; the panel's logout names its member in a hidden field), a form
  in a package's page or an administrator's HTML, `/mcp` and any other client. The name is not a
  credential and the check is not a defence against a forged request; it keeps a member from acting
  by accident.
- **Reading is not refused.** A stale tab still asks for news with the new session and draws what it
  gets; its next page is drawn for the member signed in.

## Request body length

A body that is not a form, such as JSON, is refused with 413 past `OPENPNE_MAX_BODY_BYTES`
([`bootstrap/body-length-cap.php`](../../bootstrap/body-length-cap.php)) before the framework reads
it: [`public/index.php`](../../public/index.php) checks it after the maintenance and image fast-path
answers and before the autoloader, so a longer body is never decoded. The limit is one value for
every route. A few extreme inputs that
pass validation, such as fields of characters JSON escapes, still go over it.

- A form type, its media type cut at the first `;`, `,` or space as PHP's form parser cuts it, is left
  to PHP's own limits unless `Content-Type` contains `/json` or `+json`, which Laravel decodes as
  JSON.
- The declared `Content-Length` is checked first, then at most one byte past the limit is read, so a
  chunked body or a short declared length is measured by what arrives.
- The names in a JSON body are counted before it is decoded, and more than `OPENPNE_MAX_BODY_KEYS` get the same 413.
  PHP hashes names without a secret, so 65,000 chosen to collide, which fit in the length, took five
  seconds to decode, before the route and its throttle are known and for a guest too. List items do not
  collide and are not counted.
- `/mcp` decodes its body whatever the type, so `RefuseLongMcpBody` holds every type there to the
  same limit, right after the per-IP throttle ([mcp.md](mcp.md#rate-limits)); a multipart body PHP
  has parsed leaves nothing to read.

## Response headers

`SecurityHeaders` sets one baseline on every answer the application gives. It is the outermost
global middleware: outside a route group, so `/up`, `/mcp`, the admin screens and an address with no
route carry it, and first, so an answer that any later middleware gives (a refused `Host`, the
maintenance page, a 419) unwinds through it. The `web` group runs it once more, inside the global
middleware by which `laravel/mcp` adds a policy to the OAuth consent screen: seen from outside, that
policy would pass for the screen's own and leave out `base-uri`. What does not reach the application gets less: the image
fast path and the refusal of a body that is too long send their own few headers ([images.md](images.md), "The
fast path"), the page of `php artisan down --render` sends none, and a static file gets
`nosniff` from `public/.htaccess` or the nginx settings of [installing.md](../installing.md#4-serve-it).
The one response a frame may hold is the look editor's preview, on this site alone
([look-editor.md](look-editor.md#the-preview)).

A response that aborts inside the `web` group unwinds only through the middleware it had already
entered. `SetLocale` needs the session, so it sits right after
`ShareErrorsFromSession` and ahead of the first middleware that can abort, with
`PreventRequestForgery` joined to the priority list as that anchor (`bootstrap/app.php`).

A screen whose URL or form carries a secret (the login and registration flows, password reset, the
email-change and registration-undo landings) carries `NoReferrer`: the baseline already withholds the path
cross-origin, so what `no-referrer` closes is the same-origin channel, the landing's own subresources
and follow-up requests, and `document.referrer`. It and `NoStore` are joined to the priority list
ahead of `PreventRequestForgery`, so the 419, the guest redirect and the throttle's 429 at such a URL
carry them too. The screens whose URL holds a mailed link's token (registration completion, password
reset, the email-change and registration-undo landings) carry `NoStore`, which also keeps that URL from becoming the
session's previous URL ([sessions.md](sessions.md#the-previous-url)). `no-referrer` leaves
`redirect()->back()` nothing else to follow, so a refused submission names its form
(`RegistrationController::register()`, `ResetPasswordController`), and a form that can stand on any
page, the language switch and the admin bar's, sends the page it is on for
`SameOriginReferer::namedOr()`. `NoStore:recorded` is for the screens of the admin panel and for a form
whose URL carries no secret.

### Scripts of a page

The admin screens and, unless `OPENPNE_OPERATOR_RAW_HTML` is on, the Modern pages add
`script-src 'nonce-…' 'strict-dynamic'; object-src 'none'` ([`ScriptPolicy`](../../app/Support/ScriptPolicy.php)). The
browser then runs only the scripts that the response printed with its own nonce, and what those load. HTML that found
its way into a page runs nothing: no inline script, no `onclick`, no `javascript:` link, no script of another site.
`eval` stops too.

- The root views (`admin.blade.php`, `app.blade.php`) open the policy, and `SecurityHeaders` names the nonce in the
  header only where the answer holds it. A page of another layout, Classic's and the error pages among them, has none.
  The look editor's preview has it in raw mode too.
- `'self'` is not in it: any file of the site could then be loaded as a script.
- A script in one of the root views, or printed by a package at `ModernHead` or `ModernBodyEnd`, needs
  `{!! \App\Support\ScriptPolicy::attribute() !!}` in its tag ([layout-hooks.md](layout-hooks.md#modern)).
- `<LayoutHook>` makes a package's `<script>` anew, which a trusted script may do, so those run without a nonce. It is
  the one place that does: a second one would let HTML from a member run.
- A site that lets members use Classic is protected in part only. A script that runs on a Classic page acts as the same
  member.
- While `npm run dev` runs, the pages have the policy too, and Vite marks its own scripts.

Deliberately not set:

- **A `script-src` on Classic pages, and on Modern ones in raw mode**, the look editor's preview aside: Classic's templates and themes hold inline
  scripts and `onclick`, and in raw mode an administrator's HTML may run any script.
- **`style-src`**: the components add `<style>` elements as they run, and a style does far less harm than a script.
- **`frame-src`**: a pressed YouTube frame loads `https://www.youtube-nocookie.com`, and operators'
  own HTML (Classic's free areas) may frame other sites. A policy adding `frame-src`, or `child-src`
  or `default-src` with no `frame-src`, which iframes fall back to, has to allow that origin. The
  frame's picture comes from `https://i.ytimg.com`, which `img-src`, or `default-src` in a policy with
  no `img-src`, has to allow.
- **`Cross-Origin-Resource-Policy`** in the baseline: web-public bytes (avatars, banners, the images
  of a web-public post) are served for cross-origin embedding, which `same-origin` would break.

## Inline delivery is re-encoded

An uploaded picture's stored bytes are authoritative and are never what a viewer receives inline. A
raster route serving a `files` row answers the **canonical**, or a variant drawn from it: a
full-size re-encode the image processor produced at upload, before the row was saved
([file-storage](file-storage.md), "Writing an upload"). A re-encode carries no source metadata (EXIF
with its GPS coordinates, XMP, IPTC, comments), and since the processor applies EXIF Orientation as
it draws, none is needed for the picture to stand upright. Rows imported from OpenPNE 3 get their
canonical on first view or from `openpne:image-cache warm`, by the same processor.

Only the admin monitoring route (`/admin/file/{id}/raw`) and a non-raster attachment (a file a
member posted, [attachments](attachments.md), or an OpenPNE 3 upload) stream the stored bytes; the
attachment is always `application/octet-stream` with `nosniff`, whatever its name or type says, so a
stored HTML or SVG is downloaded, never interpreted as a same-origin document.

A re-encode does not validate the container: a PNG with a wrong CRC or bytes past the end marker is
stored as uploaded if the decoder accepts it. Those bytes reach nobody but an administrator.

## Decoding an upload

Everything that decodes a stored image goes through the
[`ImageProcessor`](../../app/Files/ImageProcessor.php) seam (`OPENPNE_IMAGE_PROCESSOR`;
[images](images.md), "Processing"). The default, `GdImageProcessor`, decodes in the PHP process,
where each decoded frame is a full-canvas buffer: an animation costs frames × width × height however
small the file, so a 31 KB 1000×1000 GIF of 150 frames would cost ~650 MB. The bundled libgd takes
those buffers from PHP's `memory_limit`, a system libgd from outside it. GD is therefore built with
intervention/image's `decodeAnimation` off, so **a decode allocates one frame, never the frame
count**, and under GD a canonical or variant is a still, as in OpenPNE 3.

An out-of-memory kill is not catchable, so the processor refuses before it decodes. The upload rules
bound a member's upload, but a row imported from OpenPNE 3 never met them, so the GD processor reads
the header first and rejects a source over `ImageSourceLimit` without allocating anything. That
header check is the whole defence in the GD process; nothing serializes concurrent misses of the
same picture. It counts a header the way the bundled libgd allocates: each row is taken from PHP's
allocator, which hands a request over 3 KB whole 4 KB pages, so a row costs its width rounded up to
1024 pixels at 4 bytes each, and a JPEG whose EXIF orientation is a quarter turn counts its turned
shape too, the turn holding the source and the result at once. A canonical costs about 8 bytes per
counted pixel plus the source twice over, so with OPcache on the shipped cap decodes within PHP's
default 128M. `openpne:check` states the cap a configured `memory_limit` holds. Where PHP reports no
`GD_BUNDLED`, the same memory is taken outside `memory_limit`, where nothing but this cap bounds it.
The processor writes a JPEG, PNG or GIF canonical from the decoded image itself, and turns a JPEG
upright with `imagerotate` alone, because intervention/image's encoder and turn each keep another
full copy.

Two GD facts are accepted rather than worked around. GD cannot read an embedded ICC profile, so every
re-encode drops it and a wide-gamut photo shifts colour; imagick, which could convert the profile, is
not offered because it could not skip frames before allocating them. And libjpeg recovers from a
truncated JPEG, so cut-short bytes decode to a partial picture instead of being refused.

Under `imgproxy` the decode leaves the PHP process: the sidecar holds its own resolution and frame
budgets and is what an out-of-memory kill would take down, and the header check still runs first
against the sidecar's budget. The sidecar sees only bytes the app spooled for it, over a signed URL
to one operator-configured address; no URL a member typed reaches it. The spool is world-readable so
the sidecar's user can read it, which on a host shared with other unix users leaves each upload
readable to them for one request, bytes whose header PHP could not read included; such a host puts
the spool on a volume they do not see.

## Session lifetime

A signed-in member's session, an administrator's included, lasts up to 30 days idle or 400 days from
sign-in ([sessions.md](sessions.md#lifetimes)). That exceeds the reauthentication intervals NIST SP
800-63B-4 recommends (SHOULD: 30 days overall at AAL1, 24 hours at AAL2). What bounds a long-lived
session instead:

- a sensitive change asks for the credential again, whatever the session's age
  ([Member re-authentication](#member-re-authentication));
- a password change, confirming or removing a TOTP factor, removing a passkey or adding a first one
  without a TOTP factor end the member's other sessions, and a ban ends all of them
  ([sessions.md](sessions.md#revocation));
- a member sees their signed-in devices and ends any of them
  ([sessions.md](sessions.md#the-device-list)), and is mailed of a sign-in from a new browser
  ([Sign-in notices](#sign-in-notices));
- the long lifetime exists only on the `database` session driver, the one whose rows keep their own
  idle lifetime.

## Cookies

On a site whose session cookie is secure, the session and `XSRF-TOKEN` cookies carry a
browser-enforced name prefix ([sessions.md](sessions.md#cookie-name-prefix)). Under `__Host-`
another host under the same parent domain cannot plant them; a site that falls back to `__Secure-`
has no such guarantee.

The image cookie binds a signed variant URL to the browser it was drawn for, so the URL alone fetches
nothing. It is always host-only and is not encrypted: the check that reads it runs before the
framework, and its value is itself the secret. That value comes from the member's session, never from
the request, so a cookie planted under the unprefixed name signs nothing
([images.md](images.md), "The fast path").

The `openpne-browser` cookie decides only whether a sign-in is mailed to the member
([sessions.md](sessions.md#known-browsers)).

## Administrator content

An administrator writes four kinds of page content for Classic: the page inserts, the footer, a
banner's custom content, and the body of an `informationBox` / `freeArea` gadget. These reach every
member's page, the login page included, so by default they are Markdown rendered by
`MarkdownText::renderOperator()` ([body-text.md](body-text.md#operator-text)), which runs no script
and draws no form. An administrator therefore cannot run script in a member's session or draw a form
over the login page through these fields, which keeps the admin panel from becoming a way to take
over a member account (see "Removal alone opens no account to the panel" under
[Member two-factor authentication](#member-two-factor-authentication)).

`OPENPNE_OPERATOR_RAW_HTML=true` switches all four to raw HTML, printed as stored, and brings back
the `<head>` insert (`pc_html_head`), which has no Markdown form. It also opens the Modern inserts
(*HTML insertion settings*), printed as stored at the end of `<head>` and before `</body>` of the
Modern root view (`app.blade.php`), so on the login and admin-entry screens too. Modern writes them
once per full page load, so a page `ShellInsertions` withholds is clear of them when loaded as a
document, not when reached by an Inertia visit from a page that already ran them. It is an environment setting
because it is the host's decision: whoever sets it accepts that an administrator of that site can do
anything a page script can. Nothing in the admin panel changes it. `OPENPNE_OPERATOR_JQUERY` loads
jQuery 3 ahead of the `<head>` insert, for administrator scripts written when OpenPNE 3 loaded jQuery
(1.7.1) on every page; without raw mode it does nothing.

[`OperatorContent`](../../app/Support/OperatorContent.php) reads the switch, and the helpers and
gadget views print what its `render()` returns (`OperatorContentSinkTest`). Having no Markdown form,
the `<head>` insert (through `classic_html_slot()`) and the Modern inserts (through
`OperatorContent::modernHead()` / `modernBodyEnd()`) print only while `OperatorContent::rawHtml()`
is on, and the Modern inserts' admin screen opens only then. Each mode has its own storage,
and each admin form reads and writes only the storage of the mode in force, so switching modes
loses nothing.

An unclosed `<script>`, `<style>` or comment in the Modern `<head>` insert, or an unclosed `<script>`
in Classic's, swallows the rest of the page, the login screen's included. `openpne:clear-html` lists the inserts,
the footer and the custom CSS, and `openpne:clear-html <name>` empties one, printing what it held so that it can be corrected and
saved again. The login screen message is among them, for a reason below; a gadget or a banner is not. A host without a shell, or with the mistake in one of those, turns
`OPENPNE_OPERATOR_RAW_HTML` off, which stops printing it, while an administrator signs in through to the panel (its entry screen
prints the inserts too), then turns it back on to correct it from there.

The Modern home notice, the message on the Modern login screen, the terms of service and the privacy policy
([`OperatorText`](../../app/Support/OperatorText.php)) are each one text with a format of its own (`SnsSettingKey::formatKey()`),
Markdown until an administrator chooses HTML, which the editors offer in raw mode alone. So turning raw mode on makes no HTML of a text
written as Markdown, by an AI whose proposal was approved among others, and a text written as HTML is out of an AI's reach
([ai-proposals.md](ai-proposals.md#settings)). Text and format are saved and cached together, the format locked first, so that neither is
read with an older other.

HTML is printed as stored. A `<script>` in it does not run on a Modern page, since React puts it in through `innerHTML`; `onclick` and the
like do. For the same reason an unclosed tag ends with the text. A Classic policy page prints it into the document, where a script runs and an
unclosed tag swallows the rest of that page alone. A `<style>` in the login message can hide the form, and a `<meta>` refresh lead away from
it, so `openpne:clear-html login_message` empties it; the others are on no page an administrator signs in through. `openpne:member:cut-off`
names all four. With raw mode off, an HTML text is sanitized as it is printed (`MarkdownText::sanitizeOperatorHtml()`), which leaves its text,
links, images, lists and tables. The look editor's preview draws the notice and the login message under a script policy
([Scripts of a page](#scripts-of-a-page)), so nothing in them runs beside the panel.

What members write, the bodies of diaries, topics and events, is never HTML, whatever the switch says: it would run in every reader's session.

Custom CSS is stored as written in both modes. In Markdown mode
[`OperatorCss`](../../app/Support/OperatorCss.php) empties every reference to another host as the
stylesheet is served, so it has a member's browser contact no host but the site. No outside service
is excepted: raw mode is the one way to lift the limit. `data:` images and fonts still load, and an
inline SVG named by a fragment (`filter: url("data:…#name")`) does while it is tags and attributes
with no address in them, no text but an ASCII title, and no `style` with a string or a function. The admin page lists what does not. A theme's files are the host's and are not checked.

What Markdown mode leaves open: custom CSS, which can restyle any Classic page and so hide its text or
make a button look like another; an image from another host, which tells that host when a page was
viewed; and a link whose text misdescribes its target.

## Vulnerability reporting

[`SECURITY.md`](../../SECURITY.md) is the policy. Each site also answers `/.well-known/security.txt`
(RFC 9116, `SecurityTxtController`) pointing at the repository's advisory form and policy, because a
site does not serve the policy itself. The route is registered without the `web` group's middleware,
so a fetch starts no session and sets no cookie. A file at `public/.well-known/security.txt` is
answered by the web server ahead of the route under the shipped nginx and Apache rules, which is how
an operator names a contact of their own.
