<?php

declare(strict_types=1);

namespace App\Http\Requests\Member;

use App\Models\InviteLink;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateInviteLinkRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'days' => ['required', 'integer', Rule::in(InviteLink::DAYS)],
            'max_uses' => ['present', 'nullable', 'integer', Rule::in(array_filter(InviteLink::MAX_USES))],
        ];
    }

    public function days(): int
    {
        return (int) $this->validated('days');
    }

    public function maxUses(): ?int
    {
        $max = $this->validated('max_uses');

        return $max === null ? null : (int) $max;
    }
}
