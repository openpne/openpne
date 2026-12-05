<?php

namespace App\Http\Requests\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Http\Requests\Concerns\ClaimsReauthGrant;
use App\Http\Requests\Concerns\LimitsCredentialLength;
use App\Http\Requests\Concerns\RewordsUnreadableCredential;
use App\Models\Member;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest;

class PasskeyStoreRequest extends PasskeyRegistrationRequest
{
    use ClaimsReauthGrant;
    use LimitsCredentialLength;
    use RewordsUnreadableCredential;

    public function authorize(): bool
    {
        return $this->user() instanceof Member;
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::PasskeyAdd;
    }

    /** Sent by script on both surfaces, which start the check again themselves. */
    public function reauthAgain(): ValidationException
    {
        return ValidationException::withMessages(['reauth' => self::reauthAgainMessage()]);
    }

    /**
     * The package asks the client for a name; this app derives it from the credential instead, so
     * whatever was posted is dropped here rather than stored.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['name']);

        return $rules;
    }
}
