<?php

declare(strict_types=1);

namespace App\Http\Requests\Member;

use App\Models\InviteLink;
use App\Support\SiteMail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateInviteLinkRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        if ($this->withoutEmail()) {
            return [
                'days' => ['required', 'integer', Rule::in(InviteLink::DAYS_WITHOUT_EMAIL)],
                'max_uses' => ['required', 'integer', Rule::in(InviteLink::MAX_USES_WITHOUT_EMAIL)],
                'offers_help' => ['boolean'],
            ];
        }

        return [
            'days' => ['required', 'integer', Rule::in(InviteLink::DAYS)],
            'max_uses' => ['present', 'nullable', 'integer', Rule::in(array_filter(InviteLink::MAX_USES))],
        ];
    }

    public function authorize(): bool
    {
        return $this->withoutEmail() ? SiteMail::optionalForMembers() : SiteMail::enabled();
    }

    public function withoutEmail(): bool
    {
        return $this->boolean('without_email');
    }

    /** Only to the one person the maker chose. */
    public function offersHelp(): bool
    {
        return $this->withoutEmail() && $this->maxUses() === 1 && $this->boolean('offers_help');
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
