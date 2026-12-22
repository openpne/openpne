<?php

namespace App\Auth;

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

        if ($keep !== null) {
            DB::afterCommit(fn () => $keep->put(Auth::guard('member')->generationKey(), $generation));
        }
    }

    /**
     * The revocation alone, for a withdrawal's start: the rows are left, signed out, until the member goes, so a
     * second press of the button still passes the CSRF check and can be told why it is signed out.
     */
    public static function raiseGeneration(Member $locked): int
    {
        $locked->increment('session_generation');

        return (int) $locked->session_generation;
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
