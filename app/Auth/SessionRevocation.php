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
     * would write back a lower generation. `$keep` is the current session, which keeps its login.
     */
    public static function revokeMember(Member $locked, ?Session $keep = null): void
    {
        $locked->increment('session_generation');
        $generation = (int) $locked->session_generation;

        self::purgeMemberSessions((int) $locked->getKey(), $keep?->getId());

        if ($keep !== null) {
            DB::afterCommit(fn () => $keep->put(Auth::guard('member')->generationKey(), $generation));
        }
    }

    /**
     * On the caller's connection the delete rolls back with its transaction; on another it waits for
     * the commit and a failure is only reported, since the generation already ended the sessions.
     */
    public static function purgeMemberSessions(int $memberId, ?string $exceptSessionId = null): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        $connection = DB::connection(config('session.connection'));
        $purge = fn () => $connection->table((string) config('session.table'))
            ->where('user_id', $memberId)
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->delete();

        if ($connection === DB::connection()) {
            $purge();

            return;
        }

        DB::afterCommit(fn () => rescue($purge));
    }
}
