<?php

namespace App\Http\Requests\Member;

use App\Actions\Fortify\PasswordValidationRules;
use App\Auth\Reauth\ReauthPurpose;
use App\Http\Requests\Concerns\ClaimsReauthGrant;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

/** Shares the password rules with registration and reset, so the three stay one policy. */
class UpdatePasswordRequest extends FormRequest
{
    use ClaimsReauthGrant, PasswordValidationRules;

    public function authorize(): bool
    {
        return $this->user() instanceof Member;
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::PasswordChange;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['password' => $this->passwordRules()];
    }
}
