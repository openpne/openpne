<?php

namespace App\Features\Member;

use App\Auth\Reauth\IssueReauthGrant;
use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthStale;
use App\Auth\Reauth\ReauthTargetGone;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\PasskeyProofRequest;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Webauthn\Exception\WebauthnException;

/** See docs/internals/security.md, "Member re-authentication" and "Grants". */
class ReauthPasskeyController extends Controller
{
    /** Not the package's `passkey.verification_options`, which the login screen rewrites on every render. */
    public const OPTIONS_SLOT = 'reauth.passkey_options';

    /** A ceremony for a purpose that takes grants, which the proof slot above never issues one from. */
    public const GRANT_SLOT = 'reauth.grant_ceremony';

    public const SLOT_SHAPE = 2;

    public const PURPOSE_ATTRIBUTE = 'reauth.purpose';

    public const CEREMONY_SECONDS = 600;

    public function options(Request $request, GenerateVerificationOptions $generate, IssueReauthGrant $issue): JsonResponse|RedirectResponse
    {
        $named = $request->query('purpose');
        $purpose = is_string($named) ? ReauthPurpose::tryFrom($named) : null;
        $viewer = $this->viewer();

        // With no passkey the options would list no credential, which asks the browser for any one.
        abort_if($purpose === null || ! $viewer->passkeys()->exists(), 404);

        $grant = $purpose->grantSeconds() !== null;
        $raw = $request->query('subject');
        $subject = ($grant || $purpose->runsOnCheck()) && is_string($raw) ? $raw : null;
        if (($grant || $purpose->runsOnCheck()) && ! $purpose->admits($viewer, $subject)) {
            self::refuseWhileHeld($viewer, $purpose);
            throw $purpose->takesSubject() && ! $grant ? new ReauthTargetGone : new NotFoundHttpException;
        }

        // A header rather than the query, so the token stays out of URL logs.
        $token = $purpose === ReauthPurpose::OAuthConsent ? $request->header('X-Consent-Token') : null;
        if ($purpose === ReauthPurpose::OAuthConsent) {
            $binding = $purpose->grantBinding($subject, $token);
            try {
                if ($binding !== null) {
                    $issue->precheck($viewer, $binding);
                }
            } catch (AuthenticationException) {
                return ReauthLogin::relogin($request);
            } catch (ReauthStale) {
                return ReauthController::stale();
            }
        }

        $options = $generate($viewer);
        $slot = ['options' => WebAuthn::toJson($options), 'purpose' => $purpose->value, 'at' => now()->getTimestamp()];
        $login = ReauthLogin::identifier($request->session());

        // One ceremony per session, as before: starting one abandons the other.
        $request->session()->forget($grant ? self::OPTIONS_SLOT : self::GRANT_SLOT);
        $request->session()->put($grant ? self::GRANT_SLOT : self::OPTIONS_SLOT, $slot + [
            'subject' => $subject,
            'token' => $token,
            'member' => $viewer->getKey(),
            'login' => $login === null ? null : ReauthLogin::digest($login),
            'v' => self::SLOT_SHAPE,
        ]);

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function store(PasskeyProofRequest $request, VerifyPasskey $verify, IssueReauthGrant $issue): JsonResponse|RedirectResponse
    {
        $viewer = $this->viewer();

        try {
            ['options' => $options, 'purpose' => $purpose, 'grant' => $grant, 'subject' => $subject, 'token' => $token, 'member' => $member, 'login' => $login] = $request->ceremony();

            $identifier = ReauthLogin::identifier($request->session());
            if ($identifier === null) {
                return ReauthLogin::relogin($request);
            }

            // A ceremony begun under a login this session has since replaced answers for nothing.
            $current = $identifier === null ? null : ReauthLogin::digest($identifier);
            if ($member !== $viewer->getKey() || ($login === null ? $current !== null : $current === null || ! hash_equals($login, $current))) {
                throw ValidationException::withMessages(['credential' => __('Passkey verification session expired. Please try again.')]);
            }

            // The proof slot proves nothing for a purpose on grants.
            if (! $grant && $purpose->grantSeconds() !== null) {
                throw ValidationException::withMessages(['credential' => __('Passkey verification session expired. Please try again.')]);
            }

            // Before the assertion is verified, so a target gone since the options logs no verification.
            if ($purpose->runsOnCheck() && ! $purpose->admits($viewer, $subject)) {
                self::refuseWhileHeld($viewer, $purpose);
                throw $purpose->takesSubject() ? new ReauthTargetGone : new NotFoundHttpException;
            }

            // Read by LogPasskeyVerified off the container's request, since the package's event
            // carries only the member and the passkey.
            request()->attributes->set(self::PURPOSE_ATTRIBUTE, $purpose->value);

            // The session is saved whole, so a request that began before the pull can write the slot
            // back; the cache refuses the challenge a second time, for longer than the slot stays fresh.
            if (! Cache::add('reauth-ceremony|'.$viewer->getKey().'|'.hash('sha256', $options->challenge), 1, self::CEREMONY_SECONDS * 2)) {
                throw ValidationException::withMessages(['credential' => __('Passkey verification session expired. Please try again.')]);
            }

            if ($grant) {
                $binding = $purpose->grantBinding($subject, $token);
                $issued = $issue->withPasskey($request->session(), $viewer, $purpose, $subject, $request->credential(), $options, $binding);

                return response()->json(['grant' => $issued->id, 'expiresIn' => $issued->expires_at - now()->getTimestamp()] + ($binding?->payload() ?? []), 201);
            }

            $verify($request->credential(), $options, $viewer);
        } catch (AuthenticationException) {
            return ReauthLogin::relogin($request);
        } catch (ReauthStale) {
            return ReauthController::stale();
        } catch (ValidationException|WebauthnException $e) {
            SecurityLog::event('passkey.failed', [
                'guard' => 'member',
                'credential_id' => Base64UrlSafe::encodeUnpadded($request->credential()->rawId),
                'member_id' => $viewer->getKey(),
                'via' => 'reauth',
            ]);

            throw $e instanceof ValidationException ? $e : ValidationException::withMessages([
                'credential' => __('Unable to verify passkey. Please try again.'),
            ]);
        }

        PasskeyProof::issue($request->session(), $viewer, $purpose, $subject);

        return response()->json(['purpose' => $purpose->value]);
    }

    private static function refuseWhileHeld(Member $viewer, ReauthPurpose $purpose): void
    {
        if ($purpose->waitsForHold() && PasswordHelpers::hold($viewer) !== null) {
            throw ValidationException::withMessages(['credential' => $purpose->refusedBecause($viewer)]);
        }
    }
}
