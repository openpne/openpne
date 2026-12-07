<?php

namespace App\Http\Requests\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthTargetGone;
use App\Auth\Reauth\RequiresReauth;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

class DeletePasskeyRequest extends FormRequest
{
    use RequiresReauth;

    /** A passkey that is not the member's is a 404 before any password or code is compared, so a stale form spends no code. */
    public function authorize(): bool
    {
        $viewer = $this->user();
        if (! $viewer instanceof Member) {
            return false;
        }

        if (! $viewer->passkeys()->whereKey($this->route('id'))->exists()) {
            throw new ReauthTargetGone;
        }

        return true;
    }

    protected function verifiesReauthInAction(): bool
    {
        return true;
    }

    protected function reauthSubject(): ?string
    {
        return (string) $this->route('id');
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::PasskeyRemove;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->reauthRules();
    }
}
