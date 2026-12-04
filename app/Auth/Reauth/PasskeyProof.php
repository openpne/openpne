<?php

namespace App\Auth\Reauth;

use App\Models\Member;
use App\Models\ReauthEnding;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** See docs/internals/security.md, "Member re-authentication". */
class PasskeyProof
{
    public const SLOT = 'reauth.passkey_proof';

    private const TTL_SECONDS = 120;

    /** `$subject` is the target the ceremony's options fixed, null for a purpose without one. */
    public static function issue(Session $session, Member $member, ReauthPurpose $purpose, ?string $subject = null): void
    {
        $session->put(self::SLOT, [
            'member_id' => $member->getKey(),
            'purpose' => $purpose->value,
            'subject' => $subject,
            'login' => self::login($session),
            'binding' => $purpose->binding($member),
            'nonce' => Str::random(40),
            'at' => now()->getTimestamp(),
        ]);
    }

    public static function stands(Session $session, Member $member, ReauthPurpose $purpose, ?string $subject = null): bool
    {
        return self::pending($session, $member, $purpose, $subject) !== null;
    }

    /**
     * True for exactly one request: the session is not locked, so parallel requests read the same
     * proof and the cache's atomic add picks the winner. The add rolls back with a transaction only on the database cache store over the same connection.
     */
    public static function consume(Session $session, Member $member, ReauthPurpose $purpose, ?string $subject = null): bool
    {
        $nonce = self::pending($session, $member, $purpose, $subject);

        if ($nonce === null) {
            return false;
        }

        $session->forget(self::SLOT);

        // Kept past the proof's own age limit: the database store drops an entry in the second it expires.
        return Cache::add('reauth-proof|'.$member->getKey().'|'.$nonce, 1, self::TTL_SECONDS * 2);
    }

    private static function pending(Session $session, Member $member, ReauthPurpose $purpose, ?string $subject): ?string
    {
        $proof = $session->get(self::SLOT);

        if (! is_array($proof) || ! isset($proof['member_id'], $proof['purpose'], $proof['nonce'], $proof['at'])) {
            return null;
        }

        $age = now()->getTimestamp() - (int) $proof['at'];

        return $proof['member_id'] === $member->getKey() && $proof['purpose'] === $purpose->value
            && ($proof['subject'] ?? null) === $subject && ($proof['login'] ?? null) === self::login($session)
            && hash_equals($purpose->binding($member), (string) ($proof['binding'] ?? '')) && $age >= 0 && $age <= self::TTL_SECONDS
            && ! self::ended($proof['login'] ?? null) ? (string) $proof['nonce'] : null;
    }

    /** A locking read: inside a target-bound Action's member lock it sees a logout that committed after the request began; a proof spent before that lock is ordered by this read alone. */
    private static function ended(mixed $login): bool
    {
        return is_string($login) && ReauthEnding::query()->whereKey($login)->sharedLock()->exists();
    }

    /** Null for a login made before logins carried an identifier, which then binds nothing beyond the member. */
    private static function login(Session $session): ?string
    {
        $identifier = ReauthLogin::identifier($session);

        return $identifier === null ? null : ReauthLogin::digest($identifier);
    }
}
