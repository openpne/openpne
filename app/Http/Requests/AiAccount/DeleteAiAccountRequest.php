<?php

declare(strict_types=1);

namespace App\Http\Requests\AiAccount;

use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthTargetGone;
use App\Auth\Reauth\RequiresReauth;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Ownership is deliberately not tested here: the route's `can:manageAiAccount,member` runs first, so
 * a wrong password against a stranger's id 404s rather than answering differently from an unused id.
 * An account already being withdrawn is gone before any password or code is compared; the Action asks again under the lock.
 */
class DeleteAiAccountRequest extends FormRequest
{
    use RequiresReauth;

    public function authorize(): bool
    {
        $account = $this->route('member');
        if ($account instanceof Member && $account->withdrawal_started_at !== null) {
            throw new ReauthTargetGone;
        }

        return $this->user() instanceof Member;
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::AiAccountDelete;
    }

    protected function verifiesReauthInAction(): bool
    {
        return true;
    }

    protected function reauthSubject(): ?string
    {
        $account = $this->route('member');

        return $account instanceof Member ? (string) $account->getKey() : null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->reauthRules();
    }
}
