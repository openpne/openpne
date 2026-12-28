<?php

declare(strict_types=1);

namespace App\Auth;

use App\Auth\Reauth\ReauthLogin;
use App\Models\Member;
use App\Support\AdminRealm;
use App\Support\SecurityLog;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;

/** See docs/internals/administrators.md, "The panel's entry". */
final class AdminEntry
{
    public const SESSION_KEY = 'admin_entry';

    /** The query of its page that asks for a fresh proof while the mark still holds. */
    public const string AGAIN = 'again';

    // Every panel request rewrites the mark, so app servers whose clocks disagree by seconds must not void it.
    private const CLOCK_SKEW_SECONDS = 60;

    private const PROVEN_SECONDS = 15 * 60;

    /** Call only once the member has just proven who they are. */
    public static function stamp(Session $session, Member $member): void
    {
        $session->put(self::SESSION_KEY, self::mark($member) + ['login' => ReauthLogin::key($session)]);
    }

    /** Whether the host requires a second factor of administrators and this one holds none, which opens nothing whatever was proven. */
    public static function awaitsSecondFactor(Member $member): bool
    {
        return (bool) config('openpne.security.admin_two_factor_required') && ! $member->holdsSecondFactor();
    }

    /** For a login or a second factor's set-up that has just proven the member: stamps when it was on the way to the panel. */
    public static function stampOnTheWay(Session $session, Member $member): bool
    {
        $intended = $session->get('url.intended');
        if (! $member->isAdministrator() || ! is_string($intended) || ! AdminRealm::matchesUrl($intended) || self::awaitsSecondFactor($member)) {
            return false;
        }

        self::stamp($session, $member);

        return true;
    }

    /**
     * A set-up is itself a fresh proof with the new factor, and an authenticator app's code cannot be
     * given twice, so the entry must not ask for another right after it. Answers the panel's page the
     * set-up was on the way to, or null when it was not.
     */
    public static function completeSetup(Session $session, Member $member): ?string
    {
        $intended = $session->get('url.intended');
        if (config('openpne.security.admin_two_factor_required') && self::stampOnTheWay($session, $member)) {
            // Spent, or the next factor added in this login would count as on the way too.
            $session->forget('url.intended');
            SecurityLog::event('admin.entered', ['member_id' => $member->getKey(), 'via' => 'second_factor_setup']);

            return is_string($intended) ? $intended : null;
        }

        return null;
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
            && hash_equals($login, $mark['login']) && ! ReauthLogin::ended($login)
            && ! self::awaitsSecondFactor($member);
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

    /**
     * A request beside the page (StartSession::isBesideThePage()) moves the window only once a tenth of it has passed: with the
     * mark unchanged it stores no session, and so cannot put the old one back over what a save running with it has flashed.
     */
    public static function admit(Session $session, Member $member, bool $besideThePage = false): bool
    {
        if (! self::holds($session, $member)) {
            return false;
        }

        $now = now()->getTimestamp();
        if (! $besideThePage || $now - $session->get(self::SESSION_KEY.'.at') >= (int) config('session.lifetime') * 6) {
            $session->put(self::SESSION_KEY.'.at', $now);
        }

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
