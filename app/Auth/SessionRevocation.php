<?php

namespace App\Auth;

use App\Auth\Reauth\ReauthLogin;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** See docs/internals/sessions.md, "Revocation". */
final class SessionRevocation
{
    /**
     * `$locked` is the member row read FOR UPDATE in the caller's transaction, since a stale instance
     * would hand the kept session a lower generation. `$keep` is the current session, which keeps its login.
     */
    public static function revokeMember(Member $locked, ?Session $keep = null): void
    {
        $generation = self::raiseGeneration($locked);

        self::purgeMemberSessions((int) $locked->getKey(), $keep?->getId());
        self::dropPushDevices($locked, keepLogin: $keep === null ? null : MemberSessions::currentKey($keep));
        KnownBrowsers::forgetAllBut($locked, $keep);

        if ($keep !== null) {
            DB::afterCommit(fn () => $keep->put(Auth::guard('member')->generationKey(), $generation));
        }
    }

    /**
     * For an account stopped at the provider that signed the member in. Their browsers stay known, as nobody else
     * was in them: one who may go on after all signs in again without a mail about it. The row of `$asking`, the session
     * that found it out, stays without the login, and keeps the page they are sent back to.
     */
    public static function revokeStopped(Member $locked, ?Session $asking = null): void
    {
        self::raiseGeneration($locked);
        self::purgeMemberSessions((int) $locked->getKey(), $asking?->getId());
        self::dropPushDevices($locked, keepLogin: null);
    }

    /**
     * For a withdrawal's start: every device signs out as in revokeMember(), but the stored sessions stay until
     * the member is gone, so a second press of the button still passes the CSRF check and can be told why it is signed out.
     */
    public static function revokeWithdrawing(Member $locked): void
    {
        self::raiseGeneration($locked);
        self::dropPushDevices($locked, keepLogin: null);
        KnownBrowsers::forgetAllBut($locked, keep: null);
    }

    /**
     * Every member at once, with guests' sessions, for a site whose keys are being replaced.
     *
     * @return int the sign-ins deleted; another session driver's end as well and are not counted
     */
    public static function revokeEveryone(): int
    {
        DB::table('members')->increment('session_generation');
        DB::table('push_subscriptions')->delete();
        DB::table('known_browsers')->delete();
        if (config('session.driver') !== 'database') {
            return 0;
        }

        $sessions = DB::connection(config('session.connection'))->table((string) config('session.table'));
        $signedIn = $sessions->clone()->whereNotNull('user_id')->count();
        $sessions->delete();

        return $signedIn;
    }

    private static function raiseGeneration(Member $locked): int
    {
        $locked->increment('session_generation');

        return (int) $locked->session_generation;
    }

    /** Ends one sign-in and leaves the member's others signed in; false when it is no longer there. `$inUse` is the session asking for it. */
    public static function revokeLogin(Member $member, string $key, ?Session $inUse = null): bool
    {
        $session = array_find(MemberSessions::of($member), fn (MemberSession $session): bool => $session->key === $key);
        if ($session === null) {
            return false;
        }

        DB::transaction(function () use ($member, $session, $key, $inUse): void {
            // Before the devices are read, or one could register itself again in between and still be deleted.
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->first();
            ReauthLogin::endKey((int) $member->getKey(), $session->key, $session->signedInAt);
            self::deletePushDevices(self::pushDevicesOf($member, $key), $member);
            if ($locked !== null && $session->browser !== null) {
                KnownBrowsers::forgetBrowser($locked, $session->browser, $inUse);
            }
        });

        // After the ending commits, so an identity check that would move the session to a new id is refused by then.
        MemberSessions::forget($member, $key);

        return true;
    }

    /**
     * Where the sign-in has none under its key, its device may be one of those no sign-in is known for, so
     * all of those are named: the others, still signed in, register again on their next page.
     *
     * @return array<int, mixed>
     */
    private static function pushDevicesOf(Member $member, string $key): array
    {
        $own = $member->pushSubscriptions()->where('login_key', $key)->pluck('id')->all();

        return $own !== [] ? $own : $member->pushSubscriptions()->whereNull('login_key')->pluck('id')->all();
    }

    /** A device no sign-in is known for goes too; one still signed in registers again on its next page. */
    private static function dropPushDevices(Member $locked, ?string $keepLogin): void
    {
        self::deletePushDevices($locked->pushSubscriptions()->get(['id', 'login_key'])
            ->reject(fn ($device): bool => $keepLogin !== null && $device->getAttribute('login_key') === $keepLogin)
            ->pluck('id')->all(), $locked);
    }

    /**
     * By id, since a delete by member would lock the index gap beside another member's devices on InnoDB.
     *
     * @param  array<int, mixed>  $ids
     */
    private static function deletePushDevices(array $ids, Member $member): void
    {
        if ($ids !== []) {
            $member->pushSubscriptions()->whereKey($ids)->delete();
        }
    }

    /** Rows on a session connection other than the caller's are left to expire on purpose. */
    private static function purgeMemberSessions(int $memberId, ?string $exceptSessionId = null): void
    {
        if (config('session.driver') !== 'database' || DB::connection(config('session.connection')) !== DB::connection()) {
            return;
        }

        DB::table((string) config('session.table'))
            ->where('user_id', $memberId)
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->delete();
    }

    /** Once the member's row is gone, on whichever connection holds the sessions: no sign-in can follow for this to take. */
    public static function purgeDeletedMemberSessions(int $memberId): void
    {
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table((string) config('session.table'))->where('user_id', $memberId)->delete();
        }
    }
}
