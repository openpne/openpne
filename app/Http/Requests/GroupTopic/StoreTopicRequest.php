<?php

namespace App\Http\Requests\GroupTopic;

use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\GroupTopic\TopicInput;
use App\Features\Polls\PollDraft;
use App\Features\Polls\PollInput;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Create a topic. Posting authority is gated in authorize() — before validation runs — so an
 * unauthorized member's invalid payload gets the same 404 as a valid one and never leaks the
 * board's posting policy (the board's "every refusal is 404" contract).
 */
class StoreTopicRequest extends FormRequest
{
    public function authorize(): bool
    {
        $group = $this->route('group');
        $viewer = $this->user();
        if (! $group instanceof Group || ! $viewer instanceof Member
            || ! GroupTopicAccess::canPostTopic($group, $viewer)) {
            abort(404);
        }

        return true;
    }

    /**
     * OpenPNE 3 right-trims string fields (opValidatorString rtrim) before validating, so a
     * whitespace-only name or body is rejected as empty rather than stored blank.
     */
    protected function prepareForValidation(): void
    {
        foreach (['name', 'body'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => rtrim($this->input($field))]);
            }
        }

        PollRules::prepare($this);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['talk_from' => ['nullable', 'integer'], 'talk_to' => ['nullable', 'integer'], ...$this->textRules(), ...PostImageRules::rules(), ...PollInput::rules()];
    }

    /**
     * The text fields, shared with editing (UpdateTopicRequest).
     *
     * @return array<string, mixed>
     */
    protected function textRules(): array
    {
        return TopicInput::rules();
    }

    public function toData(): GroupTopicFormData
    {
        $validated = $this->validated();

        return TopicInput::data(
            $validated,
            isset($validated['talk_from']) ? (int) $validated['talk_from'] : null,
            isset($validated['talk_to']) ? (int) $validated['talk_to'] : null,
        );
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => __('Title'), 'body' => __('Body'), ...PostImageRules::attributes(), ...PollInput::labels()];
    }

    public function pollDraft(): ?PollDraft
    {
        return PollInput::draft($this->validated());
    }
}
