<?php

namespace App\Auth;

use App\Models\EmailChangeRequest;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** See docs/internals/sessions.md, "Revocation". */
final class SessionRevocation
{
    /**
     * `$locked` is the member row read FOR UPDATE in the caller's transaction before any plain read there, since a stale
     * instance would hand the kept session a lower generation and an earlier snapshot would hide a pending email change. `$keep` is the current session, which keeps its login.
     */
    public static function revokeMember(Member $locked, ?Session $keep = null): void
    {
        $locked->increment('session_generation');
        $generation = (int) $locked->session_generation;

        self::purgeMemberSessions((int) $locked->getKey(), $keep?->getId());

        // Looked up with a plain read first, so a member with no pending email change takes no gap lock (docs/internals/sessions.md, "Revocation").
        if (EmailChangeRequest::where('member_id', $locked->getKey())->exists()) {
            EmailChangeRequest::where('member_id', $locked->getKey())->delete();
        }

        if ($keep !== null) {
            DB::afterCommit(fn () => $keep->put(Auth::guard('member')->generationKey(), $generation));
        }
    }

    /** Rows on a session connection other than the caller's are left to expire on purpose. */
    public static function purgeMemberSessions(int $memberId, ?string $exceptSessionId = null): void
    {
        if (config('session.driver') !== 'database' || DB::connection(config('session.connection')) !== DB::connection()) {
            return;
        }

        DB::table((string) config('session.table'))
            ->where('user_id', $memberId)
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->delete();
    }
}
