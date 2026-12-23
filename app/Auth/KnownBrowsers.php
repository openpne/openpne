<?php

declare(strict_types=1);

namespace App\Auth;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthLogin;
use App\Models\KnownBrowser;
use App\Models\Member;
use App\Support\CookiePrefix;
use App\Support\UserAgentLabel;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which browsers a member has signed in from, told by a cookie that outlives the sign-in. It decides
 * only whether the member is told of a sign-in, never whether one succeeds (docs/internals/sessions.md, "Known browsers").
 */
final class KnownBrowsers
{
    /** Chrome keeps no cookie longer. */
    public const LIFETIME_DAYS = 400;

    /** A member last seen longer ago than this is mailed of the first browser too. */
    public const SEEN_WITHIN_DAYS = 90;

    /** Both the `type` and the `data.kind` of the notification row about a first browser. */
    public const NOTIFICATION = 'first_browser_recorded';

    private const COOKIE = 'openpne-browser';

    /** The site day this session last extended the browser's lifetime on; absent in a session older than this record. */
    private const SESSION_DAY = 'known_browser.day';

    /** The digest of the value the session's browser was given, by which ending the sign-in finds its row. */
    private const SESSION_BROWSER = 'known_browser.hash';

    /** The value for a browser that sent none, between beginLogin() and recordLogin(). */
    private const SESSION_OFFER = 'known_browser.offer';

    /** Whether the member was seen lately before this sign-in, between beginLogin() and recordLogin(). */
    private const SESSION_SEEN = 'known_browser.seen';

    /** The member who has just reset their password here, and the generation the reset left. */
    private const SESSION_RESET = 'known_browser.reset';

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
     * Before the sign-in replaces the session's CSRF token, which is all that a form sent twice has in common,
     * and before the Login event, on which last_login_at is overwritten.
     */
    public static function beginLogin(Session $session, Authenticatable $user): void
    {
        $session->put(self::SESSION_OFFER, self::derived($session));
        $session->put(self::SESSION_SEEN, $user instanceof Member
            && $user->last_login_at?->gt(now()->subDays(self::SEEN_WITHIN_DAYS)) === true);
    }

    /**
     * Once the member has been mailed that their password was reset: the sign-in that follows here is theirs as
     * much as the reset was. The browser is not known until then, so a failed second step is still told.
     */
    public static function expectAfterReset(Session $session, Member $member): void
    {
        $session->put(self::SESSION_RESET, [(int) $member->getKey(), (int) $member->session_generation]);
    }

    /**
     * Records the sign-in the session has just begun. Null when the member had signed in from the browser before.
     */
    public static function recordLogin(Request $request, Session $session, Member $member): ?NewBrowser
    {
        // Taken out here: the value itself is not to be stored.
        $offer = $session->pull(self::SESSION_OFFER);
        $seen = $session->pull(self::SESSION_SEEN) === true;
        $reset = $session->pull(self::SESSION_RESET);
        // Before anything that can fail, or keep() would later pass the browser off as one from before this record.
        $session->put(self::SESSION_DAY, now()->toDateString());

        $token = self::token($request) ?? (is_string($offer) ? $offer : bin2hex(random_bytes(32)));
        $session->put(self::SESSION_BROWSER, self::hash($token));
        $new = self::touch($member, $token) ? null : self::add($session, $member, $token, function (Member $locked, KnownBrowser $row) use ($request, $member, $seen, $reset): bool {
            // The sign-in that completes a registration is the member's own.
            if ($member->wasRecentlyCreated || $reset === [(int) $locked->getKey(), (int) $locked->session_generation]) {
                return false;
            }
            if ($locked->browser_recorded_at !== null || ! $seen) {
                return true;
            }
            $row->fill(['unmailed_at' => $row->last_used_at, 'unmailed_device' => UserAgentLabel::for($request->userAgent())]);
            $locked->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => self::NOTIFICATION,
                'data' => ['kind' => self::NOTIFICATION, 'device' => $row->unmailed_device],
            ]);

            return false;
        });
        self::queue($token);

        return $new;
    }

    /** The member's first browser, while no mail has told them of it. */
    public static function unmailed(Member $member): ?KnownBrowser
    {
        return KnownBrowser::where('member_id', $member->getKey())->whereNotNull('unmailed_at')->first();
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
     *
     * @param  (Closure(Member, KnownBrowser): bool)|null  $mail  decides whether to mail, and may fill the row
     */
    private static function add(Session $session, Member $member, string $token, ?Closure $mail = null): ?NewBrowser
    {
        return DB::transaction(function () use ($session, $member, $token, $mail): ?NewBrowser {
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
                return new NewBrowser($new, mail: true);
            }

            // Read first, since an UPDATE or a DELETE matching no row holds the index gap, where two members' first sign-ins deadlock on MySQL.
            $held = KnownBrowser::where('member_id', $locked->getKey())->where('token_hash', $new->token_hash)->first();
            if ($held !== null && $held->last_used_at > self::expiredAt()) {
                $held->update(['last_used_at' => $now]);

                return null;
            }

            $row = $held?->fill(['last_used_at' => $now, 'unmailed_at' => null, 'unmailed_device' => null]) ?? $new;
            $told = new NewBrowser($row, $mail === null || $mail($locked, $row));
            $row->save();
            // Never cleared, as a member with no row left has not lost their first browser but had it forgotten.
            if ($locked->browser_recorded_at === null) {
                Member::whereKey($locked->getKey())->toBase()->update(['browser_recorded_at' => now()]);
            }

            return $told;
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
