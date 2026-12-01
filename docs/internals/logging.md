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

The trail is `storage/logs/security-YYYY-MM-DD.log`, written to directly rather than through the app
stack, so pointing `LOG_STACK` at `syslog` or `stderr` leaves it on disk: ship those files on their
own. The `daily` driver rotates in-process (each write checks the date), so rotation does not
depend on cron.

## PII / injection contract

- **Actor.** The attempted identifier is logged for `login.failed` / `login.lockout` (no actor
  resolved yet), and an email address for the `email.*` events and `registration.link_printed` (the
  address is the subject).
- **Sanitisation.** Control characters in a context value — CR/LF included, which would otherwise
  forge log lines — are collapsed to a single space.

## Queue workers

Notifications are queued (`ShouldQueue`), so worker logs and the `failed_jobs` table are part of the
operational picture for the mail side of a security event (e.g. a password-change alert). The
security event listeners are synchronous because a worker no longer holds the originating request:
the `ip`/`user_agent` would be lost, and events could reorder relative to the request that caused
them.
