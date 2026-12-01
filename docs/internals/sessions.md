# Sessions

One session store serves the whole site. Everyone signs in as a member, on the `member` guard, at
`/login` (Fortify) or `/passkeys/login`; an administrator is a member holding the role, and the admin
panel reads that same session ([administrators.md](administrators.md), "The admin panel"). So
`url.intended` brings someone sent from `/admin` to the login back to the panel, and logging out
anywhere ends the session for both.

## Realms

"Realm" still names the member/admin split, by path alone
([`AdminRealm::matches()`](../../app/Support/AdminRealm.php), pinned against the real routes by
`PrefixSessionCookieTest`): the session is the same on both, and what the admin realm changes is the
administrator gate, the panel's language ([i18n.md](i18n.md)), the error pages and image URL signing.
("Surface" stays reserved for the member realm's Classic/Modern presentation.)

`/mcp` and its OAuth endpoints are a third realm with no session at all ([mcp.md](mcp.md)), and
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

## Lifetimes

The settings are `SESSION_LIFETIME` (a guest's idle minutes, every session's on a driver other than
`database`, and [the admin panel's entry](administrators.md#the-panels-entry)'s) and, for a signed-in
member, `SESSION_MEMBER_LIFETIME` (idle) and `SESSION_MEMBER_ABSOLUTE_LIFETIME` (from sign-in);
`.env.example` gives their defaults.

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
  ([`MemberSessionLifetime`](../../app/Session/MemberSessionLifetime.php)).
- **Only the `database` driver.** On any other driver nothing above applies and a member's session
  idles out at `SESSION_LIFETIME`: those drivers cannot end one member's sessions, which the long
  lifetime depends on (`App\Auth\SessionRevocation`, which deletes the member's rows and with them an
  administrator's panel access).
- **The absolute lifetime is the guard's.** [`App\Auth\SessionGuard`](../../app/Auth/SessionGuard.php)
  stamps the session at login and, before it resolves a user, drops the login from a session whose
  stamp is older than the limit. The session is not invalidated, so the request that finds it expired
  is answered as a guest's. A session that predates the stamp starts its clock at its next request.
  This check runs on every driver.

## The previous URL

`redirect()->back()`, which is how a validation error and a failed login return to their form, goes
to the URL the session recorded last.
[`App\Http\Middleware\StartSession`](../../app/Http/Middleware/StartSession.php) records it only for
a page the visitor is on: a navigation by Fetch Metadata (`Sec-Fetch-Dest`), or by the framework's
XHR rule for a client that sends none, answered by a successful HTML or Inertia page.

The response half is what keeps a client without Fetch Metadata from recording an image, a
stylesheet, the manifest or a JSON poll. What it cannot tell apart is an HTML fragment (the Classic
timeline's rows and replies): those are 2xx `text/html`, and stay out only because their scripts send
`X-Requested-With`; a fragment endpoint fetched without it would be recorded for such a client.

It is swapped in by container binding (`AppServiceProvider`), not by replacing the class in the `web`
group, so the middleware priority list still finds the session middleware under the framework's name.

## Last login

`members.last_login_at` names the calendar day of the member's last activity:
`App\Listeners\Auth\RecordLastLogin` writes it on every `member`-guard `Login` (password, passkey,
two-factor, emailed login code, post-registration) and again on the first `Authenticated` of each
later day (site timezone). The write leaves `updated_at` alone; an AI account never authenticates, so
its value stays NULL. Site operators read it (`MAX(last_login_at)`, the admin member list); members
see each other's only as a calendar day in member search (`App\Features\Member\LastLoginLabel`).
