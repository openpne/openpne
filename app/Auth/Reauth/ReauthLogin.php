<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Auth\SessionCredential;
use App\Auth\SessionGuard;
use App\Models\Member;
use App\Models\ReauthEnding;
use App\Models\ReauthGrant;
use App\Session\MemberSessionLifetime;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** The member login a grant belongs to (docs/internals/security.md, "Grants"). */
final class ReauthLogin
{
    /** Null for a login made before logins carried one. */
    public static function identifier(Session $session): ?string
    {
        $value = $session->get(self::guard()->loginKeyName());

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function digest(string $identifier): string
    {
        return ReauthGrants::digest('login', $identifier);
    }

    /** Counted from the sign-in itself, which no later request or id regeneration moves; false for a login made before logins carried an identifier. */
    public static function signedInWithin(Session $session, int $seconds): bool
    {
        $signedInAt = $session->get(self::guard()->signedInAtKey());
        $age = is_int($signedInAt) ? now()->getTimestamp() - $signedInAt : null;

        return self::identifier($session) !== null && $age !== null && $age >= 0 && $age <= $seconds;
    }

    /** The digest the session's login is ended under; null as for `identifier()`. */
    public static function key(Session $session): ?string
    {
        $identifier = self::identifier($session);

        return $identifier === null ? null : self::digest($identifier);
    }

    /** A locking read, so inside the member lock it sees a logout that committed after the transaction's first plain read. */
    public static function ended(string $key): bool
    {
        return ReauthEnding::query()->whereKey($key)->sharedLock()->exists();
    }

    /**
     * Decides only for `$locked` read FOR UPDATE in the caller's transaction; an unlocked call is an early
     * refusal. The ending is a locking read, so it sees a logout that committed after this transaction's first plain read.
     */
    public static function holds(Session $session, Member $locked): bool
    {
        $identifier = self::identifier($session);
        if ($identifier === null || ! SessionCredential::stillHolds($session, $locked)) {
            return false;
        }

        $guard = self::guard();
        $signedInAt = $session->get($guard->signedInAtKey());
        $absolute = $guard->absoluteMinutes() ?? MemberSessionLifetime::absoluteMinutes();
        if (! is_int($signedInAt) || now()->getTimestamp() - $signedInAt > $absolute * 60) {
            return false;
        }

        return ! self::ended(self::digest($identifier));
    }

    /**
     * Revokes the login's unused grants and records its end, under the member row lock; a second end
     * of the same login changes nothing. A member already gone is left alone.
     */
    public static function end(int $memberId, string $identifier, ?int $signedInAt): void
    {
        self::endKey($memberId, self::digest($identifier), $signedInAt);
    }

    /** `end()` by the key of a sign-in in the device list, which one made before logins carried an identifier has too. */
    public static function endKey(int $memberId, string $key, ?int $signedInAt): void
    {
        $now = now()->getTimestamp();
        $absolute = self::guard()->absoluteMinutes() ?? MemberSessionLifetime::absoluteMinutes();

        DB::transaction(function () use ($memberId, $key, $now, $absolute, $signedInAt): void {
            if (! Member::whereKey($memberId)->lockForUpdate()->exists()) {
                return;
            }

            // Endings before grants, the order an issue locks them in: the reverse deadlocks with another member's issue on MySQL.
            ReauthEnding::insertOrIgnore([
                'login_key' => $key,
                'member_id' => $memberId,
                'expires_at' => ($signedInAt ?? $now) + $absolute * 60 + ReauthGrants::LONGEST_SECONDS,
            ]);

            ReauthGrant::where('member_id', $memberId)->where('login_key', $key)
                ->whereNull('used_at')->whereNull('revoked_at')
                ->update(['revoked_at' => $now]);
        });
    }

    /** Ends a login that carries no identifier before anything is verified or spent: once per browser that was signed in across the change. */
    public static function relogin(Request $request): JsonResponse|RedirectResponse
    {
        Auth::guard('member')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        // For the login page either way: the dialog follows a JSON answer there itself.
        $request->session()->flash('status', __('Please sign in again to continue.'));

        if ($request->expectsJson()) {
            return response()->json(['reason' => 'relogin', 'message' => __('Please sign in again to continue.')], 401);
        }

        return redirect()->route('login');
    }

    private static function guard(): SessionGuard
    {
        $guard = Auth::guard('member');
        assert($guard instanceof SessionGuard);

        return $guard;
    }
}
