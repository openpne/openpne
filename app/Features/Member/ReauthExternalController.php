<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Auth\External\Attempt;
use App\Auth\External\ExternalSignInOnly;
use App\Auth\External\Provider;
use App\Auth\External\ProviderClient;
use App\Auth\External\SignInFailed;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthReturn;
use App\Http\Controllers\Controller;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The way to the provider for an identity check (docs/internals/security.md, "Without a password"). */
class ReauthExternalController extends Controller
{
    public function start(Request $request, string $provider, ProviderClient $client): RedirectResponse
    {
        $viewer = $this->viewer();
        $named = $request->query('purpose');
        $purpose = is_string($named) ? ReauthPurpose::tryFrom($named) : null;
        $subject = is_string($request->query('subject')) ? $request->query('subject') : null;
        $provider = array_find(ExternalAccounts::usable($viewer), static fn (Provider $one): bool => $one->key === $provider);
        abort_if($provider === null || $purpose === null || ExternalSignInOnly::asksPasswordOf($viewer), 404);
        abort_unless($purpose === ReauthPurpose::AdminEntry ? $viewer->canAccessAdmin() : $purpose->admits($viewer, $subject), 404);

        $attempt = Attempt::toConfirm((string) ReauthLogin::identifier($request->session()), $purpose, $subject);
        try {
            $url = $client->authorizationUrl($provider, $attempt);
        } catch (SignInFailed $e) {
            SecurityLog::refusal('external_sign_in.failed', ['provider' => $provider->key, 'reason' => $e->getMessage()]);

            return ReauthReturn::redirect($request, $viewer, $purpose, $subject, confirmed: false)
                ->with('error', __('Signing in with :name did not work just now. Please try again in a moment.', ['name' => $provider->name]));
        }
        $attempt->keep($request->session(), $provider);

        return redirect()->away($url);
    }
}
