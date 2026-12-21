<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Models\Member;
use App\Models\ReauthGrant;
use Illuminate\Contracts\Session\Session;

/** See docs/internals/security.md, "Grants". */
final class ReauthGrants
{
    public const SLOT = 'reauth.grant';

    /** The longest any purpose's grant lasts; a login's end is remembered this much past its absolute lifetime. */
    public const LONGEST_SECONDS = 600;

    public static function digest(string $label, string $value): string
    {
        return hash_hmac('sha256', $value, hash_hmac('sha256', 'reauth-grant|'.$label, (string) config('app.key'), true));
    }

    /**
     * Read under the member row lock the caller holds; the passkey set is a locking read, so a passkey
     * committed after this transaction's first plain read still counts.
     */
    public static function factors(Member $locked): string
    {
        $attributes = $locked->getAttributes();
        $totp = $locked->hasEnabledTwoFactorAuthentication()
            ? [(string) ($attributes['two_factor_secret'] ?? ''), (string) ($attributes['two_factor_confirmed_at'] ?? '')]
            : null;
        $passkeys = $locked->passkeys()->sharedLock()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return self::digest('factors', (string) json_encode([(string) $locked->getAuthPassword(), $totp, $passkeys]));
    }

    /**
     * Call inside the transaction that locked `$locked` and verified the proof. That lock must precede
     * the transaction's first plain read: on MySQL an earlier snapshot hides a grant issued meanwhile, which then stays live.
     */
    public static function issue(Session $session, Member $locked, ReauthPurpose $purpose, ?string $subject): ReauthGrant
    {
        $identifier = ReauthLogin::identifier($session);
        $seconds = $purpose->grantSeconds();
        if ($identifier === null || $seconds === null) {
            throw new \LogicException('A grant is only issued to a login that carries an identifier, for a purpose that takes grants.');
        }

        $now = now()->getTimestamp();

        // Read without a lock, under the member's: an UPDATE matching no row holds the index gap, where two members' issues deadlock on MySQL.
        $live = ReauthGrant::where('member_id', $locked->getKey())->where('purpose', $purpose->value)
            ->whereNull('used_at')->whereNull('revoked_at')
            // An expired grant is left alone: the claim refuses it anyway, and the daily prune may be deleting it.
            ->where('expires_at', '>', $now)->pluck('id')->all();
        if ($live !== []) {
            ReauthGrant::whereKey($live)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => $now]);
        }

        return ReauthGrant::create([
            'id' => bin2hex(random_bytes(20)),
            'member_id' => $locked->getKey(),
            'purpose' => $purpose->value,
            'subject' => $subject === null ? null : self::digest('subject', $subject),
            'factors' => self::factors($locked),
            'login_key' => ReauthLogin::digest($identifier),
            'expires_at' => $now + $seconds,
        ]);
    }

    /** After the issuing transaction commits. */
    public static function remember(Session $session, ReauthGrant $grant): void
    {
        $session->put(self::SLOT.'.'.$grant->purpose, $grant->id);
    }

    /** A candidate for showing the form the purpose opens: what claim() checks, read without its lock, so the claim still decides. */
    public static function pending(Session $session, Member $member, ReauthPurpose $purpose, ?string $subject = null): ?ReauthGrant
    {
        $held = $session->get(self::SLOT.'.'.$purpose->value);
        $identifier = ReauthLogin::identifier($session);

        return is_string($held) && $identifier !== null ? ReauthGrant::whereKey($held)
            ->where('member_id', $member->getKey())->where('purpose', $purpose->value)
            ->where('login_key', ReauthLogin::digest($identifier))
            ->where('factors', self::factors($member))
            ->where(fn ($query) => $subject === null ? $query->whereNull('subject') : $query->where('subject', self::digest('subject', $subject)))
            ->whereNull('used_at')->whereNull('revoked_at')
            ->where('expires_at', '>', now()->getTimestamp())
            ->first() : null;
    }

    /** The early check a save's form request makes; the claim decides. */
    public static function carried(Session $session, ReauthPurpose $purpose, mixed $formId): bool
    {
        $held = $session->get(self::SLOT.'.'.$purpose->value);

        return is_string($held) && is_string($formId) && hash_equals($held, $formId);
    }

    /**
     * Call inside the save's transaction, after locking `$locked`, before writing: a refusal throws, so
     * the transaction rolls back whatever it already wrote. Take that lock before the transaction's first
     * plain read: that read fixes the snapshot, and the save's later plain reads would miss what committed while it waited on the lock.
     *
     * @throws ReauthGrantRefused
     */
    public static function claim(Session $session, Member $locked, ReauthPurpose $purpose, ?string $subject, mixed $formId): void
    {
        $held = $session->get(self::SLOT.'.'.$purpose->value);
        $identifier = ReauthLogin::identifier($session);

        if (! is_string($held) || ! self::carried($session, $purpose, $formId)) {
            throw new ReauthGrantRefused(null);
        }

        if ($identifier === null || ! $purpose->admits($locked, $subject) || ! ReauthLogin::holds($session, $locked)) {
            throw new ReauthGrantRefused($held);
        }

        $now = now()->getTimestamp();
        $query = ReauthGrant::query()
            ->where('id', $held)
            ->where('member_id', $locked->getKey())
            ->where('purpose', $purpose->value)
            ->where('login_key', ReauthLogin::digest($identifier))
            ->where('factors', self::factors($locked))
            ->whereNull('used_at')->whereNull('revoked_at')
            ->where('expires_at', '>', $now);
        $subject === null ? $query->whereNull('subject') : $query->where('subject', self::digest('subject', $subject));

        if ($query->update(['used_at' => $now]) !== 1) {
            throw new ReauthGrantRefused($held);
        }
    }

    /** Read after the refused claim rolled back: true only for a grant a successful save of this login already used on the same subject. */
    public static function wasUsed(Session $session, Member $member, ReauthPurpose $purpose, ?string $subject, ?string $id): bool
    {
        $identifier = ReauthLogin::identifier($session);
        if ($id === null || $identifier === null) {
            return false;
        }
        $query = ReauthGrant::whereKey($id)
            ->where('member_id', $member->getKey())->where('purpose', $purpose->value)
            ->where('login_key', ReauthLogin::digest($identifier))
            ->whereNotNull('used_at');
        $subject === null ? $query->whereNull('subject') : $query->where('subject', self::digest('subject', $subject));

        return $query->exists();
    }
}
