<?php

namespace App\Http\Requests\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\RequiresReauth;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A TOTP holder's code is the operation's own demand (current authenticator possession), so a
 * recovery code never stands in for it. A member holding only passkeys proves themselves with one.
 */
class RegenerateMfaRequest extends FormRequest
{
    use RequiresReauth;

    public function authorize(): bool
    {
        return $this->user() instanceof Member;
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::MfaRecoveryCodes;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $viewer = $this->user();
        assert($viewer instanceof Member);

        return ['code' => [Rule::requiredIf($viewer->hasEnabledTwoFactorAuthentication()), 'nullable', 'string']] + $this->reauthRules();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $viewer = $this->user();
        assert($viewer instanceof Member);

        // Without a TOTP factor the screen offers no password field, only the passkey.
        return $viewer->hasEnabledTwoFactorAuthentication() ? [] : ['current_password.required' => __('Please confirm it is you with a passkey.')];
    }

    protected function allowsRecoveryCode(): bool
    {
        return false;
    }

    protected function asksCodeBesidePasskey(): bool
    {
        return true;
    }

    protected function verifiesReauthInAction(): bool
    {
        return true;
    }
}
