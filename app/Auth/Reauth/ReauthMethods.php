<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\External\Provider;
use App\Features\Member\ExternalAccounts;
use App\Models\Member;

/** The ways a member can pass an identity check, as both surfaces offer them. */
final class ReauthMethods
{
    /**
     * `external` stands for the password of a member who is not asked for one: the providers of their accounts, and what has just been
     * confirmed with one.
     *
     * @return array{password: bool, totp: bool, totpPaused: bool, passkey: bool, recoveryCodes: bool, external: array{providers: list<array{key: string, name: string}>, confirmed: array{purpose: string, subject: string|null, name: string}|null}|null}
     */
    public static function of(Member $member): array
    {
        $totp = $member->hasEnabledTwoFactorAuthentication();
        $password = ExternalSignInOnly::asksPasswordOf($member);
        $providers = $password ? [] : ExternalAccounts::usable($member);

        return [
            'password' => $password,
            'totp' => $totp,
            'totpPaused' => $totp && app(ReauthCodeBudget::class)->paused($member),
            'passkey' => $member->passkeys()->exists(),
            'recoveryCodes' => $member->recoveryCodes() !== [],
            'external' => $providers === [] ? null : [
                'providers' => array_map(static fn (Provider $provider): array => ['key' => $provider->key, 'name' => $provider->name], $providers),
                'confirmed' => ExternalProof::shown(request()->session(), $member),
            ],
        ];
    }

    /**
     * What stands for the password in a check of this member, for the page that asks: null for the password itself.
     *
     * @param  array{external: array{providers: list<array{key: string, name: string}>, confirmed: array{purpose: string, subject: string|null, name: string}|null}|null, ...}  $state
     * @return array{confirmed: string|null, providers: list<array{name: string, url: string}>}|null
     */
    public static function external(array $state, ReauthPurpose $purpose, ?string $subject): ?array
    {
        if ($state['external'] === null) {
            return null;
        }
        $confirmed = $state['external']['confirmed'];

        return [
            'confirmed' => $confirmed !== null && $confirmed['purpose'] === $purpose->value && $confirmed['subject'] === $subject ? $confirmed['name'] : null,
            'providers' => array_map(static fn (array $provider): array => ['name' => $provider['name'], 'url' => route('member.reauth.external', ['provider' => $provider['key'], 'purpose' => $purpose->value, 'subject' => $subject])], $state['external']['providers']),
        ];
    }

    /**
     * Strongest first, for a device that can use passkeys. New recovery codes take two factors, so a
     * TOTP member's passkey comes with an authenticator code and no recovery code proves anything.
     *
     * @param  array{password: bool, totp: bool, totpPaused: bool, passkey: bool, recoveryCodes: bool, external?: array<string, mixed>|null}  $state
     * @return list<'passkey'|'totp'|'recovery'|'password'> with an account elsewhere in the place of the password where the member has none
     */
    public static function usable(array $state, ?ReauthPurpose $purpose = null): array
    {
        $first = $state['password'] || isset($state['external']);
        if ($purpose === ReauthPurpose::MfaRecoveryCodes) {
            return $state['totp'] ? ($state['totpPaused'] ? [] : array_values(array_filter([
                $state['passkey'] ? 'passkey' : null,
                $first ? 'totp' : null,
            ]))) : ($state['passkey'] ? ['passkey'] : []);
        }

        $secondFactor = $state['totp'] || $state['passkey'];

        return array_values(array_filter([
            $state['passkey'] ? 'passkey' : null,
            $first && $state['totp'] && ! $state['totpPaused'] ? 'totp' : null,
            $first && $secondFactor && $state['recoveryCodes'] ? 'recovery' : null,
            $first && ! $secondFactor ? 'password' : null,
        ]));
    }

    /**
     * The method to go on with once the account has been confirmed.
     *
     * @param  list<string>  $usable
     */
    public static function besideAccount(array $usable): ?string
    {
        return array_find($usable, static fn (string $method): bool => $method !== 'passkey');
    }

    /**
     * Why a page offers no method at all, when the paused codes are what took the last one away.
     *
     * @param  array{password: bool, totp: bool, totpPaused: bool, passkey: bool, recoveryCodes: bool, external?: array<string, mixed>|null}  $state
     */
    public static function pausedNote(array $state, ReauthPurpose $purpose): ?string
    {
        if (! $state['totpPaused'] || self::usable($state, $purpose) !== []) {
            return null;
        }

        return $purpose === ReauthPurpose::MfaRecoveryCodes
            ? __('New recovery codes need an authenticator app code, which is paused after too many wrong ones. Try again tomorrow.')
            : __('Authenticator app codes are paused after too many wrong ones, and no recovery codes are left.');
    }
}
