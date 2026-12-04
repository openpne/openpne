<?php

namespace App\Features\Member;

use App\Auth\Reauth\IssueReauthGrant;
use App\Auth\Reauth\ReauthCodeBudget;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthMethods;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthTargetGone;
use App\Compat\RouteParityRegistry;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\ReauthConfirmRequest;
use App\Support\SurfaceResolver;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Response as InertiaResponse;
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
            'pausedNote' => $method !== null || ! $state['totpPaused'] ? null : ($purpose === ReauthPurpose::MfaRecoveryCodes
                ? __('New recovery codes need an authenticator app code, which is paused after too many wrong ones. Try again tomorrow.')
                : __('Authenticator app codes are paused after too many wrong ones, and no recovery codes are left.')),
            'layout' => $purpose->configCategory() !== null ? RouteParityRegistry::layout('member.config') : null,
            'alternatives' => array_values(array_diff($usable, [$method])),
            'back' => $purpose->classicReturnUrl($subject),
            'operation' => $purpose->operation($subject),
            'codeBesidePasskey' => $purpose === ReauthPurpose::MfaRecoveryCodes && $state['totp'],
            'from' => $from,
            'codeHelp' => $from === 'mfa' ? __('Enter the next code your authenticator app shows.') : null,
        ]);
    }

    public function store(ReauthConfirmRequest $request, ReauthPurpose $purpose, IssueReauthGrant $issue, ReauthCodeBudget $budget): JsonResponse|RedirectResponse
    {
        $viewer = $this->viewer();
        $proof = $request->proof();

        try {
            // After the password rule passed and before the transaction, so a wrong password costs no code attempt.
            if ($proof->comparesCode()) {
                $budget->reserve($viewer, $request->session());
            }

            $grant = $issue->withPassword($request->session(), $viewer, $purpose, $request->subject(), $proof);
        } catch (AuthenticationException) {
            return ReauthLogin::relogin($request);
        } catch (ValidationException $e) {
            throw $e->redirectTo($request->failureUrl());
        }

        if ($request->expectsJson()) {
            return response()->json(['grant' => $grant->id, 'expiresIn' => $grant->expires_at - now()->getTimestamp()], 201);
        }

        return redirect()->to($purpose->classicReturnUrl($request->subject()));
    }
}
