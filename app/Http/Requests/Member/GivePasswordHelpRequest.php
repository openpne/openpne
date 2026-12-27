<?php

namespace App\Http\Requests\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Http\Requests\Concerns\ClaimsReauthGrant;
use Illuminate\Foundation\Http\FormRequest;

class GivePasswordHelpRequest extends FormRequest
{
    use ClaimsReauthGrant;

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::PasswordHelpGive;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['member_id' => ['required', 'integer'], 'digits' => ['required', 'digits:6']];
    }
}
