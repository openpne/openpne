<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Auth\External\Provider;
use App\Auth\External\ProviderClient;
use App\Auth\External\SignInFailed;
use App\Auth\Reauth\ReauthMethods;
use App\Auth\Reauth\ReauthTargetGone;
use App\Features\Member\Actions\ConnectExternalAccount;
use App\Features\Member\Actions\DisconnectExternalAccount;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\ConnectExternalAccountRequest;
use App\Http\Requests\Member\DisconnectExternalAccountRequest;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/** See docs/internals/security.md, "Signing in through an identity provider". */
class MemberExternalAccountController extends Controller
{
    public function edit(): InertiaResponse|RedirectResponse
    {
        $viewer = $this->viewer();
        if (! ExternalAccounts::hasPage($viewer)) {
            return redirect()->route('member.config');
        }

        return Inertia::render('member/config/external-accounts', [
            'rows' => ExternalAccounts::rows($viewer),
            'held' => PasswordHelpers::hold($viewer) !== null,
            'reauth' => ReauthMethods::of($viewer),
        ]);
    }

    /** The check's own form, which leads on to the provider. */
    public function connect(ConnectExternalAccountRequest $request, string $subject, ProviderClient $client, ConnectExternalAccount $connect): Response
    {
        $provider = Provider::find($subject) ?? throw new ReauthTargetGone;
        try {
            // Ahead of the check, which a provider that is down would else spend for nothing.
            $client->metadata($provider);
            $attempt = $connect->begin($this->viewer(), $provider, $request->reauthProof(), $request->session());
            $url = $client->authorizationUrl($provider, $attempt);
        } catch (SignInFailed $e) {
            SecurityLog::refusal('external_sign_in.failed', ['provider' => $provider->key, 'reason' => $e->getMessage()]);

            return redirect()->to(ExternalAccounts::settingsUrl())
                ->with('error', __('Signing in with :name did not work just now. Please try again in a moment.', ['name' => $provider->name]));
        }
        $attempt->keep($request->session(), $provider);

        return Inertia::location($url);
    }

    public function disconnect(DisconnectExternalAccountRequest $request, int $subject, DisconnectExternalAccount $disconnect): RedirectResponse
    {
        $viewer = $this->viewer();
        $account = $disconnect($viewer, $subject, $request->reauthProof(), $request->session());
        SecurityLog::event('external_account.disconnected', ['member_id' => $viewer->getKey(), 'issuer' => $account->issuer]);

        return redirect()->to(ExternalAccounts::settingsUrl())
            ->with('status', __('Your :name account is disconnected.', ['name' => ExternalAccounts::nameOf($account)]));
    }
}
