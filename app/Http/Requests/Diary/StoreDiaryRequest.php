<?php

namespace App\Http\Requests\Diary;

use App\Features\Diary\Data\DiaryFormData;
use App\Features\Diary\DiaryInput;
use App\Features\Polls\PollDraft;
use App\Features\Polls\PollInput;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\PostImageRules;
use App\Support\Visibility;
use Illuminate\Foundation\Http\FormRequest;

class StoreDiaryRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        PollRules::prepare($this);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [...$this->textRules(), ...PostImageRules::rules(), ...PollInput::rules()];
    }

    /**
     * The text fields, shared with editing (UpdateDiaryRequest).
     *
     * @return array<string, mixed>
     */
    protected function textRules(): array
    {
        $rules = DiaryInput::rules($this->currentVisibility());

        // Optional, yet the field must arrive: a request without it would clear the title of an edited entry.
        return [...$rules, 'title' => ['present', ...$rules['title']]];
    }

    /** The audience being re-posted, which the rule keeps accepting; a new entry has none. */
    protected function currentVisibility(): ?Visibility
    {
        return null;
    }

    public function toData(): DiaryFormData
    {
        $validated = $this->validated();

        return DiaryInput::data($validated, Visibility::from($validated['visibility']));
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [...PostImageRules::attributes(), ...PollInput::labels()];
    }

    public function pollDraft(): ?PollDraft
    {
        return PollInput::draft($this->validated());
    }
}
