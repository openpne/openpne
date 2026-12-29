# Logging

Two log streams with different audiences: framework diagnostics and a dedicated security event
trail. Channels are in [`config/logging.php`](../../config/logging.php); the security API is
[`App\Support\SecurityLog`](../../app/Support/SecurityLog.php), and an event's name is the first
argument of its `SecurityLog::event()` call.

## Security events

Events come from listeners (most in [`app/Listeners/Security/`](../../app/Listeners/Security)) and
from direct `SecurityLog::event()` calls. A call that records a change logs immediately after the
durable mutation and **before** any notification/event dispatch: enqueueing is fallible and must
not be able to suppress the audit record of a change that already happened.

`SecurityLog::event()` never throws. The change is made by then, so a log that cannot be written (a full disk,
a file another user owns) must not turn it into an error page or stop the mail that follows. The failure goes
to the application's log if that one can be written. Call it bare, with no `rescue()` around it.

An administrator's operation is also a row the panel lists ([administrators.md](administrators.md#operation-history)).
One without an event name of its own is logged as `admin.operation`, naming the operation, whom or what
it was done to and which settings items changed.

The trail is `storage/logs/security-YYYY-MM-DD.log`, kept off the app stack
([`config/logging.php`](../../config/logging.php)), so ship those files on their own. The `daily`
driver rotates in-process (each write checks the date), so rotation does not depend on cron.

A line's time is the site's local time ([runtime.md](runtime.md#site-timezone)) with its UTC offset, in
the files of both streams, so lines can be ordered across a change of the timezone and against another server's.

### Refusals

What a visitor was refused is logged where it says something about an attack:

- `proxy_sign_in.refused`: a header of the access proxy that does not hold; `reason` says which check failed.
- `external_sign_in.failed`: an identity provider could not be asked, or what came back from it does not hold; `reason`
  says which. `external_sign_in.unknown`: an account there that no member has connected.
- `external_sign_in.registered`: whoever signed in at a provider became a member by it
  ([security.md](security.md#members-by-signing-in)).
- `external_account.disconnected`: an administrator disconnected a member's accounts.
- `external_account.stopped`: a member was logged out, as the provider no longer stands for their account; `reason` is its answer,
  `not_asked_before` for an account from before the setting, or `unreadable` for a token under another key. `external_account.unasked`: the provider could not be asked.
- `external_account.unconfirmed`: an identity check at a provider that did not count; `reason` says why.
- `admin.refused`: a signed-in member without the role at an address of the admin panel.
- `csrf.refused`: a form post the CSRF check refused. Over HTTPS a current browser on the site's own
  pages passes that check by its `Sec-Fetch-Site`, so what is left is another site's form, a program, or an
  old browser with a stale page; `origin` and `fetch_site` tell them apart. Over plain HTTP no browser sends
  that header, and a line whose `origin` is the site's own is a member with a stale page.
- `captcha.failed`: a login or registration whose CAPTCHA was wrong or missing. `answered` is `false`
  when none was sent, as from a login form drawn before the CAPTCHA was asked for.
- `throttle.hit`, `login.failed` and the `passkey.*` and `mfa.*` failures.

The first six write at most 30 lines a minute for one client address, so that nobody buries the
other lines; the thirtieth carries `more_left_out`.

A 404 or 403 on a member page is not logged. A deleted post, one whose audience was narrowed and a
link shared outside its group all answer so in ordinary use, and the web server's access log has the
address and the status.

## PII / injection contract

- **Identifiers.** The attempted identifier is logged for `login.failed` / `login.lockout` (no actor
  resolved yet), and an email address for the `email.*` events, `registration.link_printed` and an administrator invite's `registration.link_revoked` (the
  address is the subject).
- **Sanitisation.** Each control character in a context value becomes a space, CR/LF included,
  which would otherwise forge log lines.

## Queue workers

Notifications are queued (`ShouldQueue`), so worker logs and the `failed_jobs` table are part of the
operational picture for the mail side of a security event (e.g. a password-change alert). A
security event listener run on a worker would lose the request's `ip`/`user_agent`, and its events
could reorder relative to the request that caused them.
