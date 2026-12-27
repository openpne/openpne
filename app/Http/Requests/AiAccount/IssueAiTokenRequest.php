<?php

declare(strict_types=1);

namespace App\Http\Requests\AiAccount;

use App\Auth\Reauth\ReauthPurpose;
use App\Http\Requests\Concerns\ClaimsReauthGrant;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Ownership is settled first by the route's `can:manageAiAccount,member`, so a refused grant never
 * answers differently for an AI account that exists than for one that does not.
 */
class IssueAiTokenRequest extends FormRequest
{
    use ClaimsReauthGrant;

    public function authorize(): bool
    {
        return $this->user() instanceof Member;
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::AiToken;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // Absent from an unchecked box.
        return ['read_only' => ['sometimes', 'boolean'], 'settings_only' => ['sometimes', 'boolean']];
    }

    public function reauthSubject(): ?string
    {
        $member = $this->route('member');

        return $member instanceof Member ? (string) $member->getKey() : null;
    }
}
