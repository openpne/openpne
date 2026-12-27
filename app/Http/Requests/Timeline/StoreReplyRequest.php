<?php

namespace App\Http\Requests\Timeline;

use App\Features\Polls\PollDraft;
use App\Http\Requests\Concerns\MentionRules;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\SendsSticker;
use Illuminate\Foundation\Http\FormRequest;

class StoreReplyRequest extends FormRequest
{
    use SendsSticker;

    /** Characters, as OpenPNE 3's activity_data.body is string(140). */
    public const BODY_MAX = 140;

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => MentionRules::normalizeNewlines($this->input('body'))]);
        }

        PollRules::prepare($this);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // A reply has no image or audience of its own.
            'body' => ['required', 'string', 'max:'.self::BODY_MAX],
            ...MentionRules::rules(),
            ...PollRules::rules(),
        ];
    }

    /** @return list<array{member_id: int, offset: int, length: int}> */
    public function toMentions(): array
    {
        return MentionRules::normalize($this->validated('mentions', []));
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return PollRules::attributes();
    }

    public function pollDraft(): ?PollDraft
    {
        return PollRules::draft($this->validated());
    }
}
