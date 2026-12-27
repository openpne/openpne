<?php

namespace App\Http\Requests\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\RequiresReauth;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

class ChangePasswordCodeRequest extends FormRequest
{
    use RequiresReauth;

    public function authorize(): bool
    {
        $viewer = $this->user();

        return $viewer instanceof Member && ReauthPurpose::PasswordCode->admits($viewer, null);
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::PasswordCode;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->reauthRules();
    }

    protected function verifiesReauthInAction(): bool
    {
        return true;
    }
}
