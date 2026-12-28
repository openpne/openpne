<?php

declare(strict_types=1);

namespace App\Features\Member\Actions;

use App\Auth\External\Attempt;
use App\Auth\External\Identity;
use App\Auth\External\Provider;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthTargetGone;
use App\Auth\Reauth\VerifiesReauthProof;
use App\Auth\SessionCredential;
use App\Features\Member\ExternalAccounts;
use App\Models\ExternalAccount;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/** In two halves, with the trip to the provider between them. */
final class ConnectExternalAccount
{
    use VerifiesReauthProof;

    /** The member has shown it is them; what they bring back is taken under this login alone. */
    public function begin(Member $viewer, Provider $provider, ReauthProof $proof, Session $session): Attempt
    {
        return DB::transaction(function () use ($viewer, $provider, $proof, $session): Attempt {
            $locked = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($session, $locked)) {
                throw new AuthenticationException;
            }
            if (! ReauthPurpose::ExternalAccountConnect->admits($locked, $provider->key)) {
                throw new ReauthTargetGone;
            }
            $this->verifyReauthProof($locked, $proof, $session);

            return Attempt::toConnect((string) ReauthLogin::identifier($session));
        }, attempts: 3);
    }

    /**
     * @return string|null why it was refused
     *
     * @throws AuthenticationException where the login that began it is over
     */
    public function __invoke(Member $viewer, Identity $identity, string $login, Session $session): ?string
    {
        $provider = $identity->provider;
        $refused = DB::transaction(function () use ($viewer, $identity, $provider, $login, $session): string|false|null {
            $locked = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (ReauthLogin::identifier($session) !== $login || ! ReauthLogin::holds($session, $locked)) {
                throw new AuthenticationException;
            }
            $holder = ExternalAccount::holding($identity);
            if ($holder?->member_id === (int) $locked->getKey()) {
                return false;
            }
            if ($holder !== null) {
                return __('This :name account is connected to another member of this site.', ['name' => $provider->name]);
            }
            if (! ReauthPurpose::ExternalAccountConnect->admits($locked, $provider->key)) {
                return ReauthPurpose::ExternalAccountConnect->refusedBecause($locked) ?? __('Another :name account is connected already. Disconnect it first.', ['name' => $provider->name]);
            }

            return ExternalAccount::connect((int) $locked->getKey(), $identity)
                ? null
                : __('This :name account is connected to another member of this site.', ['name' => $provider->name]);
        }, attempts: 3);

        if ($refused === null) {
            ExternalAccounts::tellConnected($viewer, $identity);
        }

        return $refused ?: null;
    }
}
