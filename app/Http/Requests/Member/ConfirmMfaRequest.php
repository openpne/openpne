<?php

namespace App\Http\Requests\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Http\Requests\Concerns\ClaimsReauthGrant;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

/** `code` here is the pending factor's own code, proving the authenticator was set up. */
class ConfirmMfaRequest extends FormRequest
{
    use ClaimsReauthGrant;

    public function authorize(): bool
    {
        return $this->user() instanceof Member;
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::MfaSetup;
    }

    /** The check starts the set-up again from the version the member's row holds now. */
    public function reauthSubject(): ?string
    {
        $member = $this->user();

        return $member instanceof Member ? (string) (int) $member->mfa_setup_version : null;
    }

    /**
     * A missing code is a wrong one, which shows the set-up again rather than returning to a page without it.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['code' => ['nullable', 'string']];
    }
}
