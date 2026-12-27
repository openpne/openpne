<?php

namespace App\Http\Requests\GroupTopic;

use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Polls\PollDraft;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\Group;
use App\Models\Member;
use App\Rules\MaxBytes;
use App\Support\BodyFormat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
        return ['talk_from' => ['nullable', 'integer'], 'talk_to' => ['nullable', 'integer'], ...$this->textRules(), ...PostImageRules::rules(), ...PollRules::rules()];
    }

    // Bytes, not characters, equal to the TEXT column MySQL enforces at insert, so no migrated value
    // is locked out of re-editing.
    private const BODY_MAX_BYTES = 65535;

    /**
     * The text fields, shared with editing (UpdateTopicRequest).
     *
     * @return array<string, mixed>
     */
    protected function textRules(): array
    {
        return [
            'name' => ['required', 'string', new MaxBytes(self::BODY_MAX_BYTES)],
            'body' => ['required', 'string', new MaxBytes(self::BODY_MAX_BYTES)],
            // op3 is never author-able: it exists only on bodies migrated from OpenPNE 3.
            'format' => ['sometimes', Rule::in([BodyFormat::Plain->value, BodyFormat::Markdown->value])],
        ];
    }

    public function toData(): GroupTopicFormData
    {
        $validated = $this->validated();

        return new GroupTopicFormData(
            name: $validated['name'],
            body: $validated['body'],
            format: isset($validated['format']) ? BodyFormat::from($validated['format']) : null,
            talkFromId: isset($validated['talk_from']) ? (int) $validated['talk_from'] : null,
            talkToId: isset($validated['talk_to']) ? (int) $validated['talk_to'] : null,
        );
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => __('Title'), 'body' => __('Body'), ...PostImageRules::attributes(), ...PollRules::attributes()];
    }

    public function pollDraft(): ?PollDraft
    {
        return PollRules::draft($this->validated());
    }
}
