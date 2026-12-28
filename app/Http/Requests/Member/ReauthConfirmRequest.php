<?php

namespace App\Http\Requests\Member;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\Reauth\ExternalProof;
use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The password method of an identity check that issues a grant: a member holding a second factor
 * cannot pass on the password alone, and a recovery code always stands in for the authenticator code.
 */
class ReauthConfirmRequest extends FormRequest
{
    public const METHODS = ['passkey', 'totp', 'recovery', 'password'];

    private ?bool $holdsSecondFactor = null;

    private ?bool $holdsLiveTotp = null;

    public function authorize(): bool
    {
        $purpose = $this->purpose();
        $why = $purpose->grantSeconds() !== null && ! $purpose->admits($this->viewer(), $this->subject()) ? $purpose->refusedBecause($this->viewer()) : null;
        if ($why !== null) {
            // Under whichever field the check shows.
            throw ValidationException::withMessages(['current_password' => $why, 'code' => $why, 'recovery_code' => $why]);
        }
        abort_unless($purpose->grantSeconds() !== null && $purpose->admits($this->viewer(), $this->subject()), 404);

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'current_password' => ['bail', Rule::requiredIf(fn (): bool => ! $this->byExternal()), 'string', 'current_password:member'],
            'code' => [
                Rule::requiredIf(fn (): bool => $this->holdsLiveTotp() && ! $this->filled('recovery_code')),
                'nullable',
                'string',
            ],
            'recovery_code' => [
                Rule::requiredIf(fn (): bool => $this->holdsSecondFactor() && ! $this->holdsLiveTotp()),
                'nullable',
                'string',
            ],
            'method' => ['nullable', Rule::in(self::METHODS)],
            'auth_token' => ['nullable', 'string'],
        ];
    }

    /** The consent screen's `auth_token`, which a consent check carries. */
    public function consentToken(): ?string
    {
        $token = $this->input('auth_token');

        return is_string($token) ? $token : null;
    }

    /** What the purpose acts on, such as the AI account a token is for; admitted in authorize(). */
    public function subject(): ?string
    {
        $subject = $this->input('subject');

        return is_string($subject) ? $subject : null;
    }

    public function purpose(): ReauthPurpose
    {
        $purpose = $this->route('purpose');
        assert($purpose instanceof ReauthPurpose);

        return $purpose;
    }

    /** Snapshots read once per request, which the verifier re-checks under the member row lock. */
    public function proof(): ReauthProof
    {
        if ($this->byExternal()) {
            ExternalProof::demand($this->session(), $this->viewer(), $this->purpose(), $this->subject());

            return ReauthProof::external($this->purpose(), $this->subject(), $this->holdsSecondFactor(), $this->holdsLiveTotp(), $this->input('code'), $this->input('recovery_code'));
        }

        return ReauthProof::password(
            (string) $this->input('current_password'),
            $this->holdsSecondFactor(),
            $this->holdsLiveTotp(),
            $this->input('code'),
            $this->input('recovery_code'),
        );
    }

    protected function getRedirectUrl(): string
    {
        return $this->failureUrl();
    }

    /** Back to the same method of the same check, never to a URL the request names. */
    public function failureUrl(): string
    {
        $method = $this->input('method');

        return route('member.reauth.show', array_filter([
            'purpose' => $this->purpose()->value,
            'method' => is_string($method) && in_array($method, self::METHODS, true) ? $method : null,
            'subject' => $this->subject(),
        ], fn (?string $value) => $value !== null));
    }

    private function byExternal(): bool
    {
        return ExternalSignInOnly::passesOverPasswordOf($this->viewer()) || (blank($this->viewer()->getAuthPassword()) && ! $this->filled('current_password'));
    }

    private function holdsSecondFactor(): bool
    {
        return $this->holdsSecondFactor ??= $this->viewer()->holdsSecondFactor();
    }

    private function holdsLiveTotp(): bool
    {
        return $this->holdsLiveTotp ??= $this->viewer()->hasEnabledTwoFactorAuthentication();
    }

    private function viewer(): Member
    {
        $viewer = $this->user();
        assert($viewer instanceof Member);

        return $viewer;
    }
}
