<?php

namespace App\Features\Auth;

use App\Auth\SecondStepNotice;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PasskeyLoginRequest;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\HttpFoundation\Response;
use Webauthn\Exception\WebauthnException;
use Webauthn\PublicKeyCredentialRequestOptions;

/** See docs/internals/security.md, "Member passkeys". */
class PasskeyChallengeController extends Controller
{
    public function __construct(private readonly PasskeyChallenge $challenge) {}

    public function create(Request $request): View|InertiaResponse|RedirectResponse
    {
        if (! $this->challenge->pending($request->session())) {
            return redirect()->route('login');
        }

        if ($this->challenge->challenged($request->session()) === null) {
            return $this->expired();
        }

        return AuthScreen::render($request, 'login.passkey', 'auth.passkey-challenge', fn () => Inertia::render('auth/passkey-challenge', ['via' => SecondLoginStep::via($request)]), ['via' => SecondLoginStep::via($request)]);
    }

    /** Discoverable, as at the login screen; the assertion is held to the challenged member afterwards. */
    public function options(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        if ($this->challenge->challenged($request->session()) === null) {
            throw ValidationException::withMessages(['credential' => __('This sign-in is no longer valid. Please sign in again.')]);
        }

        $options = $generate();

        $request->session()->put(PasskeyChallenge::OPTIONS_SLOT, [
            'options' => WebAuthn::toJson($options),
            'at' => now()->getTimestamp(),
        ]);

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function store(PasskeyLoginRequest $request, VerifyPasskey $verify): Response
    {
        $session = $request->session();
        $slot = $session->pull(PasskeyChallenge::OPTIONS_SLOT);
        $member = $this->challenge->challenged($session);

        if ($member === null) {
            throw ValidationException::withMessages(['credential' => __('This sign-in is no longer valid. Please sign in again.')]);
        }

        $now = now()->getTimestamp();
        $fresh = is_array($slot) && is_string($slot['options'] ?? null) && is_int($slot['at'] ?? null)
            && $slot['at'] <= $now && $now - $slot['at'] <= PasskeyChallenge::TTL_MINUTES * 60;
        $options = $fresh ? WebAuthn::fromJson($slot['options'], PublicKeyCredentialRequestOptions::class) : null;

        // The session is saved whole, so a request that began before the pull can write the slot
        // back; the cache refuses the challenge a second time, for longer than the slot stays fresh.
        if ($options === null || ! Cache::add('passkey-challenge|'.$member->getKey().'|'.hash('sha256', $options->challenge), 1, PasskeyChallenge::TTL_MINUTES * 120)) {
            throw ValidationException::withMessages(['credential' => __('Passkey verification session expired. Please try again.')]);
        }

        try {
            $proved = $this->challenge->confirm($session, fn (Member $locked) => $verify($request->credential(), $options, $locked));
        } catch (ValidationException|WebauthnException $e) {
            SecurityLog::event('passkey.failed', [
                'guard' => 'member',
                'credential_id' => Base64UrlSafe::encodeUnpadded($request->credential()->rawId),
                'member_id' => $member->getKey(),
                'via' => 'challenge',
            ]);
            SecondStepNotice::send($request, $member);

            throw $e instanceof ValidationException ? $e : ValidationException::withMessages([
                'credential' => __('Unable to verify passkey. Please try again.'),
            ]);
        }

        if ($proved === null) {
            throw ValidationException::withMessages(['credential' => __('This sign-in is no longer valid. Please sign in again.')]);
        }

        $this->signIn($request, $proved);

        return app(PasskeyLoginResponse::class)->toResponse($request);
    }

    public function recovery(Request $request): Response
    {
        $member = $this->challenge->challenged($request->session());

        if ($member === null) {
            return $this->expired();
        }

        $code = $request->validate(['recovery_code' => ['required', 'string', 'max:100']])['recovery_code'];

        try {
            $proved = $this->challenge->confirm($request->session(), fn (Member $locked) => $locked->replaceRecoveryCode($code));
        } catch (ValidationException $e) {
            TwoFactorAuthenticationFailed::dispatch($member);

            throw $e;
        }

        if ($proved === null) {
            return $this->expired();
        }

        $this->signIn($request, $proved);

        return app(TwoFactorLoginResponse::class)->toResponse($request);
    }

    private function signIn(Request $request, Member $member): void
    {
        $this->challenge->end($request->session());
        Auth::guard('member')->login($member);
    }

    private function expired(): RedirectResponse
    {
        return redirect()->route('login')->with('error', __('This sign-in is no longer valid. Please sign in again.'));
    }
}
