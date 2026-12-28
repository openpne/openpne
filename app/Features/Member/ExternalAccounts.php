<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\External\Identity;
use App\Auth\External\Provider;
use App\Auth\WaysIn;
use App\Models\ExternalAccount;
use App\Models\Member;
use App\Notifications\Member\ExternalAccountConnectedNotification;
use App\Support\SecurityLog;
use App\Support\SurfaceResolver;
use Illuminate\Database\Eloquent\Builder;

/** The accounts elsewhere that sign a member in, as their settings show them. */
final class ExternalAccounts
{
    /** Also where a provider was taken away and an account of it is left, which the member may remove. */
    public static function hasPage(Member $member): bool
    {
        return ! $member->isAiAccount() && (Provider::all() !== [] || self::hasAny($member));
    }

    public static function hasAny(Member $member): bool
    {
        return ExternalAccount::where('member_id', $member->getKey())->exists();
    }

    /** @return list<Provider> those that sign the member in now */
    public static function usable(Member $member): array
    {
        $issuers = ExternalAccount::where('member_id', $member->getKey())->pluck('issuer')->all();

        return array_values(array_filter(Provider::all(), static fn (Provider $provider): bool => in_array($provider->issuer, $issuers, true)));
    }

    /** @return list<string> the `issuer_hash` of the providers whose accounts an address connects again */
    public static function issuersByAddress(): array
    {
        return array_values(array_map(static fn (Provider $provider): string => hash('sha256', $provider->issuer), array_filter(Provider::all(), static fn (Provider $provider): bool => $provider->ownsAddresses)));
    }

    /** @return Builder<ExternalAccount> those the member can do without, as their address connects the one they have now at its next sign-in */
    public static function replaceable(Member $member): Builder
    {
        return ExternalAccount::where('member_id', $member->getKey())->whereIn('issuer_hash', filled($member->email) ? self::issuersByAddress() : []);
    }

    /** The services a member whose password is not asked for signs in with: a new password here does not shut out who holds an account there. */
    public static function inPlaceOfPassword(object $told): ?string
    {
        $providers = $told instanceof Member && ! ExternalSignInOnly::asksPasswordOf($told) ? array_column(self::usable($told), 'name') : [];

        return $providers === [] ? null : implode(', ', $providers);
    }

    public static function settingsUrl(): string
    {
        return SurfaceResolver::resolve(request(), 'member') === SurfaceResolver::CLASSIC
            ? route('member.config', ['category' => MemberConfigCategory::ExternalAccounts->value])
            : route('member.config.external-accounts.edit');
    }

    /** @return list<array{provider: string|null, name: string, account: array{id: int, label: string|null, connectedAt: string, lastUsedAt: string|null, onlyWayIn: bool}|null}> */
    public static function rows(Member $member): array
    {
        $held = ExternalAccount::where('member_id', $member->getKey())->orderBy('id')->get()->keyBy('issuer');
        $rows = [];
        foreach (Provider::all() as $provider) {
            $rows[] = ['provider' => $provider->key, 'name' => $provider->name, 'account' => self::shown($member, $held->pull($provider->issuer))];
        }
        foreach ($held as $account) {
            $rows[] = ['provider' => null, 'name' => self::nameOf($account), 'account' => self::shown($member, $account)];
        }

        return $rows;
    }

    public static function nameOf(ExternalAccount $account): string
    {
        return self::providerOf($account)->name ?? (string) parse_url($account->issuer, PHP_URL_HOST);
    }

    /** Null once the provider is no longer set up. */
    public static function providerOf(ExternalAccount $account): ?Provider
    {
        return array_find(Provider::all(), static fn (Provider $provider): bool => $provider->issuer === $account->issuer);
    }

    public static function tellConnected(Member $member, Identity $identity): void
    {
        SecurityLog::event('external_account.connected', ['member_id' => $member->getKey(), 'provider' => $identity->provider->key]);
        rescue(static fn () => $member->notify(new ExternalAccountConnectedNotification($identity->provider->name, $member->locale ?? app()->getLocale(), $identity->provider->ownsAddresses)));
    }

    /** @return array{id: int, label: string|null, connectedAt: string, lastUsedAt: string|null, onlyWayIn: bool}|null */
    private static function shown(Member $member, ?ExternalAccount $account): ?array
    {
        return $account === null ? null : [
            'id' => $account->id,
            'label' => $account->label,
            'connectedAt' => $account->created_at->toIso8601String(),
            'lastUsedAt' => $account->last_used_at?->toIso8601String(),
            'onlyWayIn' => WaysIn::isLastAccount($member, $account),
        ];
    }
}
