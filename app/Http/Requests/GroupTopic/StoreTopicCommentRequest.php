<?php

namespace App\Http\Requests\GroupTopic;

use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Polls\PollDraft;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\PostImageRules;
use App\Http\Requests\Concerns\SendsSticker;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Rules\MaxBytes;
use Illuminate\Foundation\Http\FormRequest;

class StoreTopicCommentRequest extends FormRequest
{
    use SendsSticker;

    // Bytes, not characters, equal to the TEXT column MySQL enforces at insert.
    private const BODY_MAX_BYTES = 65535;

    /**
     * Gate commenting (membership + topic existence) before validation, so a non-member or a
     * request against a missing topic gets a uniform 404 regardless of payload validity.
     */
    public function authorize(): bool
    {
        $topic = GroupTopic::find($this->route('topic'));
        $viewer = $this->user();
        if (! $topic instanceof GroupTopic || ! $viewer instanceof Member
            || ! GroupTopicAccess::canComment($topic, $viewer)) {
            abort(404);
        }

        return true;
    }

    /**
     * OpenPNE 3 right-trims the comment body (opValidatorString rtrim) before validating, so a
     * whitespace-only comment is rejected as empty rather than stored blank.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => rtrim($this->input('body'))]);
        }

        PollRules::prepare($this);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', new MaxBytes(self::BODY_MAX_BYTES)],
            ...PostImageRules::rules(),
            ...PollRules::rules(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [...PostImageRules::attributes(), ...PollRules::attributes()];
    }

    public function pollDraft(): ?PollDraft
    {
        return PollRules::draft($this->validated());
    }
}
