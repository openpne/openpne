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
use Illuminate\Support\Facades\Cache;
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

    /** The digest of the value the session's browser was given, by which ending the sign-in finds its row. */
    private const SESSION_BROWSER = 'known_browser.hash';

    /** The value for a browser that sent none, between beginLogin() and recordLogin(). */
    private const SESSION_OFFER = 'known_browser.offer';

    /** The member who has just reset their password here, and the generation the reset left. */
    private const SESSION_RESET = 'known_browser.reset';

    /** How long a mail about a reset may take to fail and still be made up for. */
    private const RESET_MAIL_SECONDS = 7 * 86400;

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

    /** Before the sign-in replaces the session's CSRF token, which is all that a form sent twice has in common. */
    public static function beginLogin(Session $session): void
    {
        $session->put(self::SESSION_OFFER, self::derived($session));
    }

    /**
     * Once the member has been mailed that their password was reset: the sign-in that follows here needs no
     * mail of its own. The browser is not known until then, so a failed second step is still told.
     */
    public static function expectAfterReset(Session $session, Member $member): void
    {
        $session->put(self::SESSION_RESET, [(int) $member->getKey(), (int) $member->session_generation]);
    }

    /** When that mail failed after all: the sign-in after the reset is owed, whether or not it has been made. */
    public static function resetUntold(int $member, int $generation): void
    {
        // Before the browser is read, as vouched() does the two the other way round: one of them sees the other.
        Cache::put(self::resetKey('untold', $member, $generation), true, self::RESET_MAIL_SECONDS);
        $browser = Cache::get(self::resetKey('browser', $member, $generation));
        if (is_string($browser)) {
            self::delete(KnownBrowser::where('member_id', $member)->where('token_hash', $browser)->pluck('id')->all());
        }
    }

    /** Whether the mail about the reset stands for the sign-in just recorded; not where that cannot be told. */
    private static function vouched(int $member, int $generation, string $browser): bool
    {
        return rescue(fn (): bool => Cache::put(self::resetKey('browser', $member, $generation), $browser, self::RESET_MAIL_SECONDS)
            && ! Cache::has(self::resetKey('untold', $member, $generation)), false);
    }

    private static function resetKey(string $what, int $member, int $generation): string
    {
        return "password-reset-{$what}|{$member}|{$generation}";
    }

    /**
     * Records the sign-in the session has just begun: the browser's row, or null when the member had signed in
     * from it before or has just reset their password in it.
     */
    public static function recordLogin(Request $request, Session $session, Member $member): ?KnownBrowser
    {
        // Taken out here: the value itself is not to be stored.
        $offer = $session->pull(self::SESSION_OFFER);
        $login = [(int) $member->getKey(), (int) $session->get(self::guard()->generationKey(), 0)];
        $afterReset = $session->pull(self::SESSION_RESET) === $login;
        // Before anything that can fail, or keep() would later pass the browser off as one from before this record.
        $session->put(self::SESSION_DAY, now()->toDateString());

        $token = self::token($request) ?? (is_string($offer) ? $offer : bin2hex(random_bytes(32)));
        $session->put(self::SESSION_BROWSER, self::hash($token));
        $new = self::touch($member, $token) ? null : self::add($session, $member, $token);
        self::queue($token);

        // Unsaved when a revocation has ended this sign-in, and the reset vouches for nothing past one.
        return $afterReset && $new?->exists && self::vouched(...[...$login, self::hash($token)]) ? null : $new;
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

        $held = self::token($request);
        if ($day === null) {
            $token = $held ?? self::derived($session);
            if ($held === null || $session->get(self::SESSION_BROWSER) !== self::hash($held)) {
                // Known only once the browser sends the value back: a public file's response goes out without its
                // cookies, and until the session is stored with the digest, ending the sign-in would not find the row.
                $session->put(self::SESSION_BROWSER, self::hash($token));
                self::queue($token);

                return;
            }
            if (! self::touch($member, $token)) {
                self::add($session, $member, $token);
            }
            self::queue($token);
        } elseif ($held !== null && self::touch($member, $held)) {
            self::queue($held);
        }

        $session->put(self::SESSION_DAY, $today);
    }

    /** The browser a session's data says its sign-in was made from, as forgetBrowser() takes it. */
    public static function browserIn(mixed $data): ?string
    {
        $hash = is_array($data) ? data_get($data, self::SESSION_BROWSER) : null;

        return is_string($hash) ? $hash : null;
    }

    /** Call with the member's row locked. The next sign-in from any browser but the kept session's is a first one again. */
    public static function forgetAllBut(Member $locked, ?Session $keep): void
    {
        $kept = $keep?->get(self::SESSION_BROWSER);
        self::delete(KnownBrowser::where('member_id', $locked->getKey())
            ->when(is_string($kept), fn ($query) => $query->where('token_hash', '!=', $kept))->pluck('id')->all());
    }

    /** Call with the member's row locked. The browser in use stays known when an earlier sign-in of its own is ended. */
    public static function forgetBrowser(Member $locked, string $browser, ?Session $inUse): void
    {
        if ($inUse?->get(self::SESSION_BROWSER) === $browser) {
            return;
        }

        self::delete(KnownBrowser::where('member_id', $locked->getKey())->where('token_hash', $browser)->pluck('id')->all());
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

            $now = now()->getTimestamp();
            $new = new KnownBrowser([
                'member_id' => $locked->getKey(),
                'token_hash' => self::hash($token),
                'last_used_at' => $now,
            ]);
            if (self::revoked($session, $locked)) {
                return $new;
            }

            // Read first, since an UPDATE or a DELETE matching no row holds the index gap, where two members' first sign-ins deadlock on MySQL.
            $held = KnownBrowser::where('member_id', $locked->getKey())->where('token_hash', $new->token_hash)->first();
            if ($held === null) {
                $new->save();

                return $new;
            }

            $expired = $held->last_used_at <= self::expiredAt();
            $held->update(['last_used_at' => $now]);

            return $expired ? $held : null;
        });
    }

    private static function revoked(Session $session, Member $locked): bool
    {
        return $locked->is_login_rejected
            || (int) $session->get(self::guard()->generationKey(), 0) !== (int) $locked->session_generation
            || ReauthLogin::ended(MemberSessions::currentKey($session));
    }

    /** By id, the order a revocation's delete locks in: by the unique index the two deadlock on MySQL. */
    private static function touch(Member $member, string $token): bool
    {
        $id = self::row($member, $token)->value('id');

        return $id !== null && KnownBrowser::whereKey($id)->update(['last_used_at' => now()->getTimestamp()]) > 0;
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

    /**
     * For a browser that sent none: from the CSRF token, so that a form sent twice and the requests of one page
     * load agree on the value.
     */
    private static function derived(Session $session): string
    {
        $csrf = $session->token();

        return is_string($csrf) && $csrf !== '' ? ReauthGrants::digest('browser', $csrf) : bin2hex(random_bytes(32));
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
