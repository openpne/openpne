<?php

declare(strict_types=1);

namespace App\Auth;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthLogin;
use App\Models\KnownBrowser;
use App\Models\Member;
use App\Support\CookiePrefix;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;

/**
 * Which browsers a member has signed in from, told by a cookie that outlives the sign-in. It decides
 * only whether the member is told of a sign-in, never whether one succeeds (docs/internals/sessions.md, "Known browsers").
 */
final class KnownBrowsers
{
    /** Chrome keeps no cookie longer. */
    public const LIFETIME_DAYS = 400;

    private const COOKIE = 'openpne-browser';

    /** The site day this session last extended the browser's lifetime on; absent in a session older than this record. */
    private const SESSION_DAY = 'known_browser.day';

    public static function cookieName(): string
    {
        return CookiePrefix::apply(self::COOKIE);
    }

    /** Rows last used at or before this are expired, as their cookies are. */
    public static function expiredAt(): int
    {
        return now()->subDays(self::LIFETIME_DAYS)->getTimestamp();
    }

    /** Whether the member has signed in from the request's browser before. */
    public static function knows(Request $request, Member $member): bool
    {
        $token = self::token($request);

        return $token !== null && self::row($member, $token)->exists();
    }

    /**
     * Records the sign-in the session has just begun: the browser's row, or null when the member had signed in from it before.
     */
    public static function recordLogin(Request $request, Session $session, Member $member): ?KnownBrowser
    {
        // Before anything that can fail, or adopt() would later pass the browser off as one from before this record.
        $session->put(self::SESSION_DAY, now()->toDateString());

        $token = self::token($request) ?? bin2hex(random_bytes(32));
        $new = self::touch($member, $token, MemberSessions::currentKey($session))
            ? null
            : self::add($session, $member, $token);
        self::queue($token);

        return $new;
    }

    /**
     * Once a day for a signed-in session: extends a known browser, so that one in daily use is still known when
     * its session reaches the absolute lifetime, and adopts the browser of a session opened before this record existed.
     */
    public static function keep(Request $request, Session $session, Member $member): void
    {
        $day = $session->get(self::SESSION_DAY);
        $today = now()->toDateString();
        if ($day === $today || (int) $session->get(self::guard()->getName()) !== (int) $member->getKey()) {
            return;
        }

        $token = self::token($request);
        if ($day === null) {
            // Derived from the login, so the requests of one page load agree on the value.
            $token ??= ReauthGrants::digest('browser', ReauthLogin::identifier($session) ?? $session->getId());
            if (! self::touch($member, $token)) {
                self::add($session, $member, $token);
            }
            self::queue($token);
        } elseif ($token !== null && self::touch($member, $token)) {
            self::queue($token);
        }

        $session->put(self::SESSION_DAY, $today);
    }

    /** Call with the member's row locked. The next sign-in from any browser but the kept login's is a first one again. */
    public static function forgetAllBut(Member $locked, ?string $keepLogin): void
    {
        self::delete(KnownBrowser::where('member_id', $locked->getKey())
            ->when($keepLogin !== null, fn ($query) => $query->where('login_key', '!=', $keepLogin))->pluck('id')->all());
    }

    /** Call with the member's row locked. */
    public static function forgetLogin(Member $locked, string $login): void
    {
        self::delete(KnownBrowser::where('member_id', $locked->getKey())->where('login_key', $login)->pluck('id')->all());
    }

    /**
     * Under the member's lock, where a revocation deletes, so a login it ended leaves no browser known: that
     * one's row is returned unsaved. Null when a simultaneous request added the row first.
     */
    private static function add(Session $session, Member $member, string $token): ?KnownBrowser
    {
        return DB::transaction(function () use ($session, $member, $token): ?KnownBrowser {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return null;
            }

            $login = MemberSessions::currentKey($session);
            $now = now()->getTimestamp();
            $new = new KnownBrowser([
                'member_id' => $locked->getKey(),
                'token_hash' => self::hash($token),
                'login_key' => $login,
                'last_used_at' => $now,
            ]);
            if (self::revoked($session, $locked, $login)) {
                return $new;
            }

            // Read first, since an UPDATE or a DELETE matching no row holds the index gap, where two members' first sign-ins deadlock on MySQL.
            $held = KnownBrowser::where('member_id', $locked->getKey())->where('token_hash', $new->token_hash)->first();
            if ($held === null) {
                $new->save();

                return $new;
            }

            $expired = $held->last_used_at <= self::expiredAt();
            $held->update(['login_key' => $login, 'last_used_at' => $now]);

            return $expired ? $held : null;
        });
    }

    private static function revoked(Session $session, Member $locked, string $login): bool
    {
        return $locked->is_login_rejected
            || (int) $session->get(self::guard()->generationKey(), 0) !== (int) $locked->session_generation
            || ReauthLogin::ended($login);
    }

    private static function touch(Member $member, string $token, ?string $login = null): bool
    {
        return self::row($member, $token)
            ->update(['last_used_at' => now()->getTimestamp()] + ($login === null ? [] : ['login_key' => $login])) > 0;
    }

    /** @return Builder<KnownBrowser> */
    private static function row(Member $member, string $token): Builder
    {
        return KnownBrowser::where('member_id', $member->getKey())
            ->where('token_hash', self::hash($token))
            ->where('last_used_at', '>', self::expiredAt());
    }

    /**
     * By id, since a delete by member would lock the index gap beside another member's rows on InnoDB.
     *
     * @param  array<int, mixed>  $ids
     */
    private static function delete(array $ids): void
    {
        if ($ids !== []) {
            KnownBrowser::whereKey($ids)->delete();
        }
    }

    private static function token(Request $request): ?string
    {
        // Not get(), which throws on a cookie sent as an array: that must read as an unknown browser.
        $value = $request->cookies->all()[self::cookieName()] ?? null;

        return is_string($value) && preg_match('/^[0-9a-f]{64}$/D', $value) === 1 ? $value : null;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function queue(string $token): void
    {
        Cookie::queue(self::cookieName(), $token, self::LIFETIME_DAYS * 24 * 60);
    }

    private static function guard(): SessionGuard
    {
        $guard = Auth::guard('member');
        assert($guard instanceof SessionGuard);

        return $guard;
    }
}
