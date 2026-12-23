<?php

namespace App\Http\Requests\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Http\Requests\Concerns\ClaimsReauthGrant;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

/** The primary member (id 1) and an administrator are refused in authorize() so it is a 403, not the exception WithdrawMember would throw. */
class WithdrawalRequest extends FormRequest
{
    use ClaimsReauthGrant;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof Member && (int) $user->getKey() !== 1 && ! $user->isAdministrator();
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::Withdrawal;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['confirm' => ['accepted']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['confirm.accepted' => __('Tick the box to withdraw.')];
    }
}
