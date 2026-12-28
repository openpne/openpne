<?php

declare(strict_types=1);

namespace App\Features\Member\Actions;

use App\Auth\External\Attempt;
use App\Auth\External\ExternalSignInOnly;
use App\Auth\External\Identity;
use App\Auth\Reauth\ExternalProof;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthPurpose;
use App\Models\ExternalAccount;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;

/** Takes a sign-in the provider has just had made for the word of the member without a password. */
final class ConfirmWithExternalAccount
{
    /**
     * @return string|null why it was refused
     *
     * @throws AuthenticationException where the login that asked is over
     */
    public function __invoke(Member $viewer, Identity $identity, Attempt $attempt, ReauthPurpose $purpose, Session $session): ?string
    {
        if (ReauthLogin::identifier($session) !== $attempt->login || ! ReauthLogin::holds($session, $viewer)) {
            throw new AuthenticationException;
        }

        $name = ['name' => $identity->provider->name];
        $account = ExternalAccount::holding($identity);
        $refused = match (true) {
            $account === null || $account->member_id !== (int) $viewer->getKey() => ['account', __('That is not the :name account you sign in here with. Please use that one.', $name)],
            $identity->signedInAt === null => ['time_unsaid', ExternalSignInOnly::inForce()
                ? __(':name does not say when you signed in there, so this site cannot tell that it is you. Use a passkey if you have one. If not, please ask whoever runs this site.', $name)
                : __(':name does not say when you signed in there, so this site cannot tell that it is you. Use a passkey if you have one. If not, log out and set a password from the login page, by "Forgot your password?".', $name)],
            ! $identity->signedInSince($attempt->at) => ['not_anew', __(':name did not have you sign in again. Please try once more, and sign in there.', $name)],
            default => null,
        };
        SecurityLog::event($refused === null ? 'external_account.confirmed' : 'external_account.unconfirmed', [
            'member_id' => $viewer->getKey(), 'provider' => $identity->provider->key, 'purpose' => $purpose->value,
        ] + ($refused === null ? [] : ['reason' => $refused[0]]));
        if ($refused !== null) {
            return $refused[1];
        }

        assert($account !== null);
        ExternalProof::issue($session, $viewer, $purpose, $attempt->subject, $account);

        return null;
    }
}
