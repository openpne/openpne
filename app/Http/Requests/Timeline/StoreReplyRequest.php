<?php

namespace App\Http\Requests\Timeline;

use App\Features\Polls\PollDraft;
use App\Features\Polls\PollInput;
use App\Features\Timeline\TimelineBody;
use App\Http\Requests\Concerns\MentionRules;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\SendsSticker;
use Illuminate\Foundation\Http\FormRequest;

class StoreReplyRequest extends FormRequest
{
    use SendsSticker;

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => TimelineBody::normalize($this->input('body'))]);
        }

        PollRules::prepare($this);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // A reply has no image or audience of its own.
            'body' => TimelineBody::rules(),
            ...MentionRules::rules(TimelineBody::MAX),
            ...PollInput::rules(),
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
        return PollInput::labels();
    }

    public function pollDraft(): ?PollDraft
    {
        return PollInput::draft($this->validated());
    }
}
