<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupWord;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Models\Group;
use App\Models\GroupWord;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class GroupWordRequest extends FormRequest
{
    public function authorize(): bool
    {
        $group = $this->route('group');
        $viewer = $this->user();
        abort_unless($group instanceof Group && $viewer instanceof Member && GroupTalkAccess::canPost($group, $viewer), 404);

        return true;
    }

    /** One line each: a word is not a page. */
    protected function prepareForValidation(): void
    {
        foreach (['word', 'meaning'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => Str::trim(preg_replace('/\s+/u', ' ', $this->input($field)) ?? $this->input($field))]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $group = $this->route('group');

        return [
            'word' => [
                'required', 'string', 'min:2', 'max:'.GroupWord::WORD_MAX,
                Rule::unique('group_words')->where('group_id', $group->getKey())->ignore($this->route('word')),
            ],
            'meaning' => ['required', 'string', 'max:'.GroupWord::MEANING_MAX],
            'message' => ['nullable', 'integer', Rule::exists('group_messages', 'id')->where('group_id', $group->getKey())],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['word' => __('Word'), 'meaning' => __('What it means')];
    }

    /** @return array{word: string, meaning: string, group_message_id: int|null} */
    public function word(): array
    {
        $v = $this->validated();

        return ['word' => $v['word'], 'meaning' => $v['meaning'], 'group_message_id' => isset($v['message']) ? (int) $v['message'] : null];
    }
}
