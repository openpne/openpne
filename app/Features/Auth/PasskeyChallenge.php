<?php

namespace App\Features\Auth;

use App\Auth\TwoFactorLoginRequest;
use App\Models\Member;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/** See docs/internals/security.md, "Member passkeys". */
class PasskeyChallenge
{
    /** Distinct from Fortify's `login.id`, so neither challenge's POST accepts the other's slot. */
    public const SLOT = 'login.passkey';

    /** Not the package's `passkey.verification_options`, which the login screen rewrites on every render. */
    public const OPTIONS_SLOT = 'login.passkey_options';

    public const TTL_MINUTES = 10;

    public function start(Session $session, Member $member): void
    {
        $session->forget(['login.id', TwoFactorLoginRequest::GENERATION, self::OPTIONS_SLOT]);
        $session->put(self::SLOT, [
            'member_id' => $member->getKey(),
            'generation' => (int) $member->session_generation,
            'password' => $this->mac((string) $member->password),
            'email' => $this->mac((string) $member->email),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->getTimestamp(),
        ]);
    }

    public function pending(Session $session): bool
    {
        $slot = $session->get(self::SLOT);

        return is_array($slot) && isset($slot['member_id'], $slot['password'], $slot['email'], $slot['expires_at']);
    }

    /**
     * Null, and the slot dropped, once the challenge no longer stands. Password and address are
     * re-read because a guest session outlives the revocation their change performs, a factor
     * confirmed since must take the TOTP challenge instead, and one removed since leaves nothing
     * to prove.
     */
    public function challenged(Session $session): ?Member
    {
        $slot = $session->get(self::SLOT);
        $member = $this->pending($session) ? Member::find($slot['member_id']) : null;

        if ($member === null || ! $this->stands($slot, $member)) {
            $this->end($session);

            return null;
        }

        return $member;
    }

    /**
     * Re-checks the challenge under the member's row lock and runs the proof there, so a change that
     * voids it either commits first and is seen or waits until the proof commits. Null, and the slot
     * dropped, when it no longer stands; a proof that throws leaves it standing.
     *
     * @param  Closure(Member): mixed  $prove
     */
    public function confirm(Session $session, Closure $prove): ?Member
    {
        $slot = $session->get(self::SLOT);
        $member = $this->pending($session) ? DB::transaction(function () use ($slot, $prove): ?Member {
            $locked = Member::whereKey($slot['member_id'])->lockForUpdate()->first();
            if ($locked === null || ! $this->stands($slot, $locked)) {
                return null;
            }

            $prove($locked);

            return $locked;
        }) : null;

        if ($member === null) {
            $this->end($session);
        }

        return $member;
    }

    public function end(Session $session): void
    {
        $session->forget([self::SLOT, self::OPTIONS_SLOT]);
    }

    /**
     * A slot written before the generation existed carries none and counts as 0, the column's default.
     *
     * @param  array{member_id: mixed, generation?: int, password: string, email: string, expires_at: int}  $slot
     */
    private function stands(array $slot, Member $member): bool
    {
        return $slot['expires_at'] >= now()->getTimestamp()
            && ! $member->is_login_rejected
            && (int) ($slot['generation'] ?? 0) === (int) $member->session_generation
            && ! $member->isAiAccount()
            && ! $member->hasEnabledTwoFactorAuthentication()
            && $member->passkeys()->exists()
            && hash_equals($slot['password'], $this->mac((string) $member->password))
            && hash_equals($slot['email'], $this->mac((string) $member->email));
    }

    private function mac(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }
}
