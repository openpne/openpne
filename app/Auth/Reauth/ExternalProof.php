<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Auth\External\ExternalSignInOnly;
use App\Features\Member\ExternalAccounts;
use App\Models\ExternalAccount;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A sign-in just made at the provider of a connected account, which stands where a member without a password would give
 * theirs (docs/internals/security.md, "Without a password").
 */
final class ExternalProof
{
    private const string SLOT = 'reauth.external_proof';

    /** The account the login's last identity check was made with, which a first password leaves connected. */
    private const string LAST = 'reauth.external_account';

    /** Long enough to type the code of the second factor after coming back. */
    private const int SECONDS = 300;

    public static function issue(Session $session, Member $member, ReauthPurpose $purpose, ?string $subject, ExternalAccount $account): void
    {
        $session->put(self::SLOT, [
            'member_id' => $member->getKey(),
            'purpose' => $purpose->value,
            'subject' => $subject,
            'account' => $account->id,
            'login' => ReauthLogin::key($session),
            'binding' => $purpose->binding($member),
            'nonce' => Str::random(40),
            'at' => now()->getTimestamp(),
        ]);
    }

    /**
     * What the page that asks shows as done.
     *
     * @return array{purpose: string, subject: string|null, name: string}|null
     */
    public static function shown(Session $session, Member $member): ?array
    {
        $slot = $session->get(self::SLOT);
        $purpose = is_array($slot) ? ReauthPurpose::tryFrom((string) ($slot['purpose'] ?? '')) : null;
        $account = $purpose === null ? null : self::account($session, $member, $purpose, $slot['subject'] ?? null);

        return $purpose === null || $account === null ? null : ['purpose' => $purpose->value, 'subject' => $slot['subject'] ?? null, 'name' => ExternalAccounts::nameOf($account)];
    }

    /** @throws ValidationException where none stands */
    public static function demand(Session $session, Member $member, ReauthPurpose $purpose, ?string $subject): void
    {
        if (self::account($session, $member, $purpose, $subject) === null) {
            throw self::lapsed();
        }
    }

    /**
     * Last in the transaction that verified everything else, so that a mistyped code does not send the member to the provider
     * again. For one request alone, as with PasskeyProof::consume().
     *
     * @throws ValidationException
     */
    public static function consume(Session $session, Member $locked, ReauthPurpose $purpose, ?string $subject): void
    {
        $account = self::account($session, $locked, $purpose, $subject) ?? throw self::lapsed();
        $nonce = (string) $session->get(self::SLOT.'.nonce');
        $session->forget(self::SLOT);
        if (! Cache::add('reauth-proof|'.$locked->getKey().'|'.$nonce, 1, self::SECONDS * 2)) {
            throw self::lapsed();
        }
        $session->put(self::LAST, $account->id);
    }

    public static function lastAccount(Session $session): ?int
    {
        $id = $session->get(self::LAST);

        return is_int($id) ? $id : null;
    }

    public static function forgetLast(Session $session): void
    {
        $session->forget(self::LAST);
    }

    private static function lapsed(): ValidationException
    {
        return ValidationException::withMessages(['current_password' => __('Please confirm it is you again.')]);
    }

    private static function account(Session $session, Member $member, ReauthPurpose $purpose, ?string $subject): ?ExternalAccount
    {
        $proof = $session->get(self::SLOT);
        // A password that has been set since is what is asked for from then on.
        if (! is_array($proof) || ExternalSignInOnly::asksPasswordOf($member)) {
            return null;
        }
        $age = now()->getTimestamp() - (int) ($proof['at'] ?? 0);
        $login = $proof['login'] ?? null;
        if (($proof['member_id'] ?? null) !== $member->getKey() || ($proof['purpose'] ?? null) !== $purpose->value || ($proof['subject'] ?? null) !== $subject
            || ! is_string($login) || $login !== ReauthLogin::key($session) || ReauthLogin::ended($login)
            || ! hash_equals($purpose->binding($member), (string) ($proof['binding'] ?? '')) || $age < 0 || $age > self::SECONDS) {
            return null;
        }

        return ExternalAccount::whereKey($proof['account'] ?? 0)->where('member_id', $member->getKey())->first();
    }
}
