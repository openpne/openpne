<?php

namespace App\Features\Member;

use App\Auth\Reauth\IssueReauthGrant;
use App\Auth\Reauth\PasskeyRegistrationBinding;
use App\Auth\Reauth\ReauthCodeBudget;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthMethods;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthStale;
use App\Auth\Reauth\ReauthTargetGone;
use App\Compat\RouteParityRegistry;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\ReauthConfirmRequest;
use App\Models\Member;
use App\Support\SurfaceResolver;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** See docs/internals/security.md, "Member re-authentication" and "Grants". */
class ReauthController extends Controller
{
    use RespondsWithSurface;

    /** Classic's confirmation page; Modern checks in a dialog on the purpose's own page. */
    public function show(Request $request, ReauthPurpose $purpose): View|InertiaResponse|RedirectResponse
    {
        $viewer = $this->viewer();
        $raw = $request->query('subject');
        $subject = is_string($raw) ? $raw : null;
        abort_unless($purpose->hasCheckPage(), 404);
        if (! $purpose->admits($viewer, $subject)) {
            throw $purpose->runsOnCheck() && $purpose->takesSubject() ? new ReauthTargetGone : new NotFoundHttpException;
        }

        if (SurfaceResolver::resolve($request, 'member') !== SurfaceResolver::CLASSIC) {
            return redirect()->to($purpose->modernUrl($subject));
        }

        $state = ReauthMethods::of($viewer);
        $usable = ReauthMethods::usable($state, $purpose);
        $asked = $request->query('method');
        $method = is_string($asked) && in_array($asked, $usable, true) ? $asked : ($usable[0] ?? null);

        // Fortify refuses the code that just confirmed the factor until its time step passes; the recovery codes page says it came from there.
        $from = $purpose === ReauthPurpose::MfaRecoveryCodes && $request->query('from') === 'mfa' ? 'mfa' : null;

        return view('member.reauth', [
            'purpose' => $purpose,
            'subject' => $subject,
            'lead' => $purpose->confirmLead($subject),
            'method' => $method,
            'pausedNote' => ReauthMethods::pausedNote($state, $purpose),
            'layout' => $purpose->configCategory() !== null ? RouteParityRegistry::layout('member.config') : null,
            'alternatives' => array_map(
                fn (string $other) => ['method' => $other, 'url' => route('member.reauth.show', ['purpose' => $purpose->value, 'method' => $other, 'subject' => $subject, 'from' => $from])],
                array_values(array_diff($usable, [$method])),
            ),
            'back' => $purpose->classicReturnUrl($subject),
            'operation' => $purpose->operation($subject),
            'codeBesidePasskey' => $purpose === ReauthPurpose::MfaRecoveryCodes && $state['totp'],
            'from' => $from,
            'codeHelp' => $from === 'mfa' ? __('Enter the next code your authenticator app shows.') : null,
            // The session's own: a consent check carries the token of the screen this session drew last.
            'consentToken' => $purpose === ReauthPurpose::OAuthConsent ? $request->session()->get('authToken') : null,
        ]);
    }

    public function store(ReauthConfirmRequest $request, ReauthPurpose $purpose, IssueReauthGrant $issue, ReauthCodeBudget $budget): Response
    {
        $viewer = $this->viewer();
        $proof = $request->proof();
        $binding = $purpose->grantBinding($request->subject(), $request->consentToken());

        try {
            // Unlocked, ahead of the budget, so a stale start brings no pause closer; the locked check decides.
            $binding?->check(Member::findOrFail($viewer->getKey()));

            // After the password rule passed and before the transaction, so a wrong password costs no code attempt.
            if ($proof->comparesCode()) {
                $budget->reserve($viewer, $request->session());
            }

            $grant = $issue->withPassword($request->session(), $viewer, $purpose, $request->subject(), $proof, $binding);
        } catch (AuthenticationException) {
            return ReauthLogin::relogin($request);
        } catch (ReauthStale) {
            return $request->expectsJson() ? self::stale() : redirect()->to($purpose->classicReturnUrl($request->subject()));
        } catch (ValidationException $e) {
            throw $e->redirectTo($request->failureUrl());
        }

        $made = $binding?->payload() ?? [];
        if ($request->expectsJson()) {
            return response()->json(['grant' => $grant->id, 'expiresIn' => $grant->expires_at - now()->getTimestamp()] + $made, 201);
        }

        if ($purpose === ReauthPurpose::MfaSetup) {
            /** @var array{qrCode: string, secret: string, version: int} $made */
            return MfaSetupPage::classic($made, $grant->id);
        }

        return redirect()->to($purpose->classicReturnUrl($request->subject()));
    }

    /** Adding a first passkey right after signing in (docs/internals/security.md, "Member passkeys"); a sign-in that does not count leads to the check. */
    public function storeRecentLogin(Request $request, IssueReauthGrant $issue, PasskeyRegistrationBinding $binding): Response
    {
        $purpose = ReauthPurpose::PasskeyAdd;

        try {
            $grant = $issue->withRecentLogin($request->session(), $this->viewer(), $binding);
        } catch (AuthenticationException) {
            return ReauthLogin::relogin($request);
        } catch (ReauthStale) {
            return $request->expectsJson() ? self::stale() : redirect()->route('member.reauth.show', ['purpose' => $purpose->value]);
        }

        return $request->expectsJson()
            ? response()->json(['grant' => $grant->id, 'expiresIn' => $grant->expires_at - now()->getTimestamp()] + $binding->payload(), 201)
            : redirect()->to($purpose->classicReturnUrl());
    }

    /** The page drew a state that has since changed, which it reloads to show. */
    public static function stale(): JsonResponse
    {
        return response()->json(['reason' => 'stale'], 409);
    }
}
