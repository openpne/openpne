<?php

declare(strict_types=1);

namespace App\Auth;

use App\Auth\Reauth\ReauthLogin;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;

/** See docs/internals/administrators.md, "The panel's entry". */
final class AdminEntry
{
    public const SESSION_KEY = 'admin_entry';

    // Every panel request rewrites the mark, so app servers whose clocks disagree by seconds must not void it.
    private const CLOCK_SKEW_SECONDS = 60;

    private const PROVEN_SECONDS = 15 * 60;

    /** Call only once the member has just proven who they are. */
    public static function stamp(Session $session, Member $member): void
    {
        $session->put(self::SESSION_KEY, self::mark($member) + ['login' => ReauthLogin::key($session)]);
    }

    /** Only under the login it was stamped in, until that login ends, so a session saved back after a logout opens nothing. */
    public static function holds(Session $session, Member $member): bool
    {
        $mark = $session->get(self::SESSION_KEY);
        $login = ReauthLogin::key($session);
        if (! is_array($mark) || ! is_int($mark['at'] ?? null) || ! is_string($mark['credential'] ?? null)
            || ! is_string($mark['login'] ?? null) || $login === null) {
            return false;
        }

        $current = self::mark($member);
        $age = now()->getTimestamp() - $mark['at'];

        return ($mark['member_id'] ?? null) === $current['member_id']
            && ($mark['generation'] ?? null) === $current['generation']
            && hash_equals($current['credential'], $mark['credential'])
            && $age >= -self::CLOCK_SKEW_SECONDS && $age <= (int) config('session.lifetime') * 60
            && hash_equals($login, $mark['login']) && ! ReauthLogin::ended($login);
    }

    /** A mark stamped before `proven_at` existed has none, and is never fresh. */
    public static function provenRecently(Session $session, Member $member): bool
    {
        $provenAt = $session->get(self::SESSION_KEY.'.proven_at');
        if (! is_int($provenAt) || ! self::holds($session, $member)) {
            return false;
        }

        $age = now()->getTimestamp() - $provenAt;

        return $age >= -self::CLOCK_SKEW_SECONDS && $age <= self::PROVEN_SECONDS;
    }

    public static function admit(Session $session, Member $member): bool
    {
        if (! self::holds($session, $member)) {
            return false;
        }

        $session->put(self::SESSION_KEY.'.at', now()->getTimestamp());

        return true;
    }

    public static function binding(Member $member): string
    {
        $mark = self::mark($member);

        return $mark['generation'].'|'.$mark['credential'];
    }

    /** @return array{member_id: mixed, generation: int, credential: string, at: int, proven_at: int} */
    public static function mark(Member $member): array
    {
        return [
            'member_id' => $member->getKey(),
            'generation' => (int) $member->admin_generation,
            'credential' => Auth::guard('member')->hashPasswordForCookie((string) $member->getAuthPassword()),
            'at' => now()->getTimestamp(),
            'proven_at' => now()->getTimestamp(),
        ];
    }
}
