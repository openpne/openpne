# Sessions

One session store serves the whole site. Everyone signs in as a member, on the `member` guard, at
`/login` (Fortify) or `/passkeys/login`; an administrator is a member holding the role, and the admin
panel reads that same session ([administrators.md](administrators.md), "The admin panel"). So
`url.intended` brings someone sent from `/admin` to the login back to the panel, and logging out
anywhere ends the session for both.

## Realms

"Realm" still names the member/admin split, by path alone
([`AdminRealm::matches()`](../../app/Support/AdminRealm.php), pinned against the real routes by
`PrefixSessionCookieTest`): the session is the same on both, and what differs by realm, such as the
administrator gate, the panel's language ([i18n.md](i18n.md)), the error pages and image URL signing,
asks that one predicate.
("Surface" stays reserved for the member realm's Classic/Modern presentation.)

`/mcp`, the OAuth token endpoint and client registration are a third realm with no session at all
([mcp.md](mcp.md); the consent screen `/oauth/authorize` is a member page), and
`/.well-known/security.txt` holds none either: it is registered without the `web` group's middleware
([security.md](security.md#vulnerability-reporting)). `PrefixSessionCookie` still runs there (it is
global), and naming a cookie nothing sets is harmless; a test asserts the response carries no cookie
and writes no session row.

## Cookie-name prefix

The session cookie and the `XSRF-TOKEN` cookie are both issued under the session config's path,
domain and Secure flag, and both take a prefix the browser enforces, chosen from that config on every
request ([`CookiePrefix`](../../app/Support/CookiePrefix.php)). `session.secure` is on with an
explicit `SESSION_SECURE_COOKIE` or with `force_https`.

A browser accepts a `__Secure-` cookie only with the Secure attribute over HTTPS, and a `__Host-`
cookie only when it also carries no Domain attribute and Path=/, so a plain-HTTP host stays
unprefixed or login breaks, and a site that scopes its cookie to a parent domain or a sub-path keeps
`__Secure-`. A `__Host-` cookie belongs to the one host that set it: another host under the same
parent domain cannot plant a cookie of that name for it. A `__Secure-` cookie carries no such
guarantee: on a site that scopes its cookies to a parent domain or a sub-path, another host under
that domain can still plant an `XSRF-TOKEN` cookie.

The image cookie ([images.md](images.md), "The fast path") is not under this rule: it ignores
`session.domain` and `session.path`, so it is host-only at `/` on every site and takes `__Host-`
wherever `session.secure` is on.

The Modern shell declares the `XSRF-TOKEN` name in `<meta name="xsrf-cookie">` for the JS that echoes
the cookie in `X-XSRF-TOKEN`; Classic and the admin realm send the page-embedded token instead.

A change of prefix renames the cookies: everyone re-logs in once on the deploy that brings a
session-cookie prefix. A `SESSION_COOKIE` an operator has already prefixed (`__Secure-`/`__Host-`) is
passed through unchanged; the operator then owns satisfying the browser's prefix terms.
symfony/http-foundation refuses to build such a cookie when `session.secure` is false (an explicit
`SESSION_SECURE_COOKIE=false` without `force_https`), or a `__Host-` one carries a domain or a path
other than `/`.

## Lifetimes

The settings are `SESSION_LIFETIME` (a guest's idle minutes, every session's on a driver other than
`database`, and [the admin panel's entry](administrators.md#the-panels-entry)'s) and, for a signed-in
member, `SESSION_MEMBER_LIFETIME` (idle) and `SESSION_MEMBER_ABSOLUTE_LIFETIME` (from sign-in);
`.env.example` gives their defaults (120 minutes, 30 days and 400 days).

A member stays signed in through the session alone: the `member` guard issues no remember-me cookie
and ignores one a browser still holds (it answers with a cookie that clears it), and `Member` names no
remember-token column, so nothing writes `members.remember_token`. Why the member values are what they
are is in [security.md](security.md#session-lifetime).

- **Idle lifetime is per row.**
  [`RealmDatabaseSessionHandler`](../../app/Session/RealmDatabaseSessionHandler.php) replaces the
  framework's `database` handler and reads `sessions.user_id`, which the handler stamps from the
  default guard on every write. The default guard is `member` on every request, the admin realm's
  included; a request served under another would write the row as a guest's and cut the session to
  `SESSION_LIFETIME`.
- **The cookies follow.** The session cookie and `XSRF-TOKEN` of a response to a signed-in member, the
  admin panel's included, expire at the member lifetime
  ([`MemberSessionLifetime`](../../app/Session/MemberSessionLifetime.php)); with
  `SESSION_EXPIRE_ON_CLOSE` both keep the framework's expiry.
- **Only the `database` driver.** On any other driver nothing above applies and a member's session
  idles out at `SESSION_LIFETIME`: the idle lifetime per row is `RealmDatabaseSessionHandler`'s.
- **The absolute lifetime is the guard's.** [`App\Auth\SessionGuard`](../../app/Auth/SessionGuard.php)
  stamps the session at login and, before it resolves a user, drops the login from a session whose
  stamp is older than the limit. The session is not invalidated, so the request that finds it expired
  is answered as a guest's. A session that predates the stamp starts its clock at its next request.
  This check runs on every driver.

- **A request that changed nothing does not store the session.** The pages open in browsers ask for news every few
  seconds, and each would update its row, which on SQLite shuts out every other write. When the data is what the
  handler read, it leaves it alone, so a request begun before another one stored something does not put the old
  session back over it. It brings `last_activity`, the member, the address and the browser up to date when one of
  the last three differs, and otherwise every two minutes, or every tenth of the idle limit when that is shorter:
  a session can end that much early. With `SESSION_ENCRYPT` the data differs each time, so every request stores it.
- **Expired rows go a few thousand at a time.** The framework collects garbage before a page is
  answered, on 2 requests in 100, so the handler's `gc()` bounds what one run deletes, oldest first,
  and a larger backlog takes several runs. That run can delete the very row the request came with: a
  browser returning with an expired cookie keeps its session id, so the row read as expired counts as
  absent, and what the request puts in the session (the first step of a two-factor sign-in, a form's
  token) is inserted if the row is gone. The insert brings back nothing of the old session, which was
  read as empty; a row that was read live is still only updated, so one a revocation deletes meanwhile
  stays deleted.

## What a guest's form leaves

A form that fails validation flashes its input into the session, and a visitor without a session gets
a row per request. [`GuestFlashLimit`](../../app/Session/GuestFlashLimit.php), run as a guest's
session is saved, keeps 64 KB of old input as the session's JSON writes it (about 10,000 Japanese
characters) and as much of the error messages, leaving out a value that does not fit, and drops an
error bag whose name is over 100 bytes. A signed-in member's input is kept whole, since a long diary
entry has to come back.

## What is flashed for the next page

The framework drops what was flashed (the errors of a refused form and its input, a status such as "Saved") at the end
of the first request after the one that flashed it, whichever that is. A page also asks for things in the background:
the count of unread items, a picture, the text of a preview. One of those between a form's answer and the page it
leads to would take the errors, and the page would then show a refused save as one that went through.
[`StartSession`](../../app/Http/Middleware/StartSession.php) therefore keeps the flash past a request that asks for
JSON, that says it is an XHR without being an Inertia visit, or that is for a picture, a script or a frame. A fetch of
HTML that says neither still uses it up, as it cannot be told from a page where the browser sends no Fetch Metadata.
Over plain HTTP, where none is sent, so do a script and a frame; a picture is known there by its `Accept`.

That covers a request that read the session after the flash was stored. One that read it before is harmless only while it
changes nothing ("A request that changed nothing does not store the session", above), so a request in the background should
leave the session's values as they are. On another driver, and with `SESSION_ENCRYPT`, every request stores the session: there such
a request stores what it finds at its end and not what it read at its start, or a flash that the page has used up
meanwhile would come back.

## A 404 for a new visitor

A scanner asks for one missing URL after another and keeps no cookie, so each request would insert a
session row, and SQLite writes one at a time. `StartSession` saves nothing and sends neither the session
cookie nor `XSRF-TOKEN` when the answer is a 404, the visitor is a guest who sent no session cookie, the
session holds nothing but what every session starts with, and the page carries no form that needs the token. Anyone who
already has the cookie is served as on any other page.

The Classic error page can carry a form in its side banner. The language selector is there by default, so
the switch does not need the session:
[`PreventRequestForgery`](../../app/Http/Middleware/PreventRequestForgery.php) also accepts it from a page
of the site's own host and port, by the `Origin` header, where the browser sends no `Sec-Fetch-Site`, as
over plain HTTP. A `no-referrer` page (`/register` while registration is closed) makes the browser send
`Origin: null`, so a selector there has the session saved. The switch then starts the session that holds the language. Any other form with a token,
a package's for example, has the session saved as usual. A script that posts the token of
`<meta name="csrf-token">` from such a page is not seen by this check.

## Revocation

Start at [`App\Auth\SessionGuard`](../../app/Auth/SessionGuard.php) and
[`App\Auth\SessionRevocation`](../../app/Auth/SessionRevocation.php).

- **A per-member generation, checked where the login is read.** The guard records
  `members.session_generation` in the session at login, from the instance whose credentials were
  checked, and compares it with the row, together with `is_login_rejected`, each time it reads the
  login from the session, before the `Authenticated` event. A route-level middleware such as
  `auth.session` would miss every route it is not attached to. A session that carries no value counts
  as 0, the column's default, so adding the column signs no one out.
- **Revoking raises it.** `SessionRevocation::revokeMember()` raises the value on the row its caller
  holds locked, which ends every session signed in before it on any driver; lifting a ban brings none
  back. A ban leaves the password and the second factors as they are, and the panel says so where it is lifted. A caller that keeps the current device passes its session, which is handed the new value once
  the transaction commits, so a rollback leaves it unchanged. Deleting the member's `database` rows
  is housekeeping, done inside that transaction; a `session.connection` other than the caller's keeps
  its rows until they expire, since a delete there after the commit would also take a sign-in made
  since. A withdrawal raises the value at its start and leaves the rows, signed out, so that a second
  press of the button keeps its CSRF token and is told that the withdrawal has started
  (`GuestLoginRedirect`). Once the member's row is gone it deletes the rows that still name the member, on
  either connection, as no sign-in can follow; one a device used since the start names no one and expires as a guest's. A pending email change's link, confirmed without a session, holds only while the generation
  it was requested at is the member's (`EmailChangeRequest::isLiveFor()`), so the revocation writes
  nothing for it: on InnoDB a delete there would lock gaps in the pending rows' unique index against
  other members' requests.
- **A logout holds against a request still under way.** Such a request saves the session it read after the
  logout dropped it, signed in, and hands the browser its cookie back. The `database` handler updates its
  row and never inserts one, but an identity check moves the session to a new id, whose row is inserted;
  the other drivers store it again in any case. So the guard also asks whether the login has been ended
  (`reauth_endings`, [security.md](security.md), "Grants"): one query by key for each request of a
  signed-in member. **Accepted:** a login from before logins carried an identifier is not asked about, and a
  logout that arrives after a check moved the id, and before its answer reached the browser, comes with the
  old id, finds nobody signed in and ends nothing, except on `cookie`.
- **It ends the pushes too.** A push subscription carries the key of the sign-in it was registered
  from (`push_subscriptions.login_key`, the key the device list uses), and a revocation deletes the member's subscriptions but the
  kept login's ([notifications.md](notifications.md), "Web push").
- **Rechecked under the lock.** An action that mints a credential, registers a device for push or keeps the
  current device runs `SessionCredential::stillHolds()` on the member row it locked, before it changes
  anything, so such an action from a request that passed the door before a revocation committed is refused.
- **A half-finished sign-in carries it too.** The value read when the password was checked rides
  beside Fortify's `login.id` (`App\Auth\TwoFactorLoginRequest`) and in the passkey challenge's slot
  (`PasskeyChallenge`), and the challenge ends once it differs, so finishing the second step does not
  undo a revocation made during it.
- **A revoked session is answered as a guest's.** It keeps its CSRF token, for the reason an over-age
  one does, and loses the rest; `CurrentDeviceLogout` lets the image cookie go
  ([images.md](images.md#the-fast-path)).
- **Accepted:** a request from the kept device already in flight when the value is raised writes its
  session back with the old value as it ends, and that device signs out too.

## What the browser keeps

Inertia keeps the props of each page in the browser's history, and Back draws them before the server is
asked. Over HTTPS they are encrypted with a key the tab holds, and the login screen of either surface drops
the key. A page that was loaded as a document comes back from the browser's cache in the same way, so the
answer to any request that signs the member out has the browser clear that cache (`Clear-Site-Data`, HTTPS
only too). A login ended from another device leaves no session to sign out of: the first page such a browser
asks for is told by the image cookie it still holds (`StartSession`, which renews it with each page of a
member), and answered the same way. One that ran
out by lying idle has no such cookie left either, so its cached pages stay until the browser drops them. After either, Back asks the server and draws nothing of the member's. The page data in the first document is taken out
once it is read, as a logout loads no new one. A site served over plain HTTP has neither.

## The device list

`/member/config/devices` (Classic: `?category=devices`) shows a member their own sign-ins and ends one
of them, or all but the one in use. Neither asks for an identity check: ending a sign-in opens nothing.

- **What is listed** is every `sessions` row naming the member that the guard would still accept
  ([`MemberSessions`](../../app/Auth/MemberSessions.php)): same login, same generation, inside both
  lifetimes. The payload is decoded for this, so nothing is stored for the list. The name comes from
  the row's user agent ([`UserAgentLabel`](../../app/Support/UserAgentLabel.php)), which a client may
  set to anything.
- **A device is named by a digest of its login identifier**, never by the session id, which is the
  cookie's secret. The digest outlives an id regeneration, so a list left open still names the same
  device. A session signed in before logins carried an identifier is named by a digest of its id, which
  nothing moves: the identity check has it sign in again first.
- **Ending one** (`SessionRevocation::revokeLogin()`) ends the login as its own logout would
  ([security.md](security.md), "Grants"), under the key the list names it by, deletes its push subscriptions, then deletes its rows; the
  generation stays, so no other device is signed out. A request the device still has running updates its
  row and never inserts it, so it brings nothing back. The next request opens an empty session, so a
  form left open there is answered with a 419.
- **Ending the others** raises the generation, keeping the current session. Both routes hold the
  session's lock (`->block()`), so a second press reads the value the first one left instead of being
  refused as revoked or saving the old one back.
- **On a driver other than `database`** sessions cannot be found by member: the page says so and
  offers only the second.
- **Accepted:** a device passing an identity check as its login is ended may be moving to a new
  session id, whose row is then inserted after the delete. That session shows in the list again, and
  passes no identity check, since its login has ended.

## Known browsers

A member is mailed when they sign in from a browser they had not signed in from
([security.md](security.md#sign-in-notices)). What tells the browsers apart is the `openpne-browser`
cookie, an unguessable value that is encrypted and takes the session cookie's prefix, path and domain.
[`KnownBrowsers`](../../app/Auth/KnownBrowsers.php) keeps its SHA-256 digest in `known_browsers`, one
row for each member who signed in from the browser. The row holds no address and no user agent, and the
cookie signs nobody in.

- **It outlives a logout** on purpose, or every sign-in after one would be a first one. It lasts 400
  days, the longest Chrome keeps a cookie, from the last day the browser was used signed in, not from
  the sign-in: a session in daily use reaches its absolute lifetime on day 400, and its browser would
  otherwise be forgotten with it. The cookie and the row are extended once a site day.
- **A revocation forgets.** The session holds the digest too, so ending one sign-in deletes its browser's
  row, unless that is the browser in use, and whatever raises the generation deletes every row but the kept session's, so an intruder's browser is a first one again. That
  reaches a browser that has already signed out too, which no device list shows. A sign-in is recorded
  under the member's row lock and only while it still holds.
- **A session older than the record** has its browser made known without a mail, so adding the record mails
  nobody who is signed in. It is given the cookie until it sends it back, since a public file's response
  goes out without its cookies, and only then is the row written: by then the stored session holds the
  digest, so ending the sign-in at any moment leaves no row behind. Any other session whose cookie is missing is given none.
- **A new value is derived from the session's CSRF token** under the application key, so a sign-in form
  sent twice, and the requests of one page load, agree on it and make one browser.
- **Accepted:** where the cookie takes no `__Host-` prefix, another host under the same domain can plant
  the value of a browser of its own, and a member who then signs in makes that browser known as theirs.
  It still needs the password.

## The previous URL

`redirect()->back()`, which is how a validation error and a failed login return to their form, goes
to the request's `Referer` (the framework's `UrlGenerator::previous()`), and to the URL the session
recorded last only when the request has none. A browser's cross-origin `Referer` names the page that
made the request, or only its origin, so the one outside site a third party can send the visitor
back to is its own. The app's own code in `app/` and `routes/` does not rely on that and does not
call it: it redirects to a fixed route, or through
[`SameOriginReferer`](../../app/Support/SameOriginReferer.php), which follows the `Referer` only
when it is under `url('/')`; `RefererRedirectTest` keeps it that way, and the framework's
validation-failure redirect, `redirect()->guest()` (except on a GET page request), and vendor
packages still call it.
[`App\Http\Middleware\StartSession`](../../app/Http/Middleware/StartSession.php) records the
session's URL only for a page the visitor is on. Its check of the response is what keeps a client
without Fetch Metadata from recording an image, a stylesheet, the manifest or a JSON poll. What it
cannot tell apart is an HTML fragment (the Classic timeline's rows and replies): those are 2xx
`text/html`, and stay out only because their scripts send `X-Requested-With`; a fragment endpoint
fetched without it would be recorded for such a client. A page the Modern menu fetches on a press is not
recorded, since the visit may never follow, and when it does it sends nothing: the session then holds an older
page. The `Referer` is what names the right one, so
[`referrer-policy.ts`](../../resources/js/lib/referrer-policy.ts) lifts the login screen's `no-referrer`, which a
client-side visit would otherwise carry into every page until a full load.

It is swapped in by container binding (`AppServiceProvider`), not by replacing the class in the `web`
group, so the middleware priority list still finds the session middleware under the framework's name.

## Last login

`members.last_login_at` names the calendar day of the member's last activity:
`App\Listeners\Auth\RecordLastLogin` writes it on every `member`-guard `Login` (password, passkey,
two-factor, passkey challenge, post-registration) and again on the first `Authenticated` of each
later day (site timezone). Site operators read it (`MAX(last_login_at)`, the admin member list); members
see each other's only as a calendar day in member search (`App\Features\Member\LastLoginLabel`).
