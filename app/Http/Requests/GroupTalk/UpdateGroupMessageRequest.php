<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupTalk;

use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTalk\TalkBody;
use App\Http\Requests\Concerns\MentionRules;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateGroupMessageRequest extends FormRequest
{
    /** Ahead of validation, whose answer would otherwise tell a stranger that the message exists. */
    public function authorize(): bool
    {
        $group = $this->route('group');
        $message = $this->route('message');
        $viewer = $this->user();
        abort_unless(
            $group instanceof Group && $message instanceof GroupMessage && $viewer instanceof Member
                && $message->group_id === $group->getKey()
                && GroupTalkPermissions::for($group, $viewer)->canEdit($message),
            404,
        );

        return true;
    }

    protected function prepareForValidation(): void
    {
        $body = $this->input('body');

        if ($body === null) {
            // As StoreGroupMessageRequest: an emptied field arrives as null.
            $this->merge(['body' => '']);
        } elseif (is_string($body)) {
            $this->merge(['body' => TalkBody::normalize($body)]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // An attachment stands on its own, so its words may be taken away.
            'body' => ['nullable', 'string', 'max:'.TalkBody::MAX, Rule::requiredIf(fn (): bool => $this->route('message')->images()->doesntExist())],
            ...MentionRules::rules(TalkBody::MAX),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['body.required' => __('Enter a message.')];
    }

    protected function getRedirectUrl(): string
    {
        return route('group.talk.edit', ['group' => $this->route('group'), 'message' => $this->route('message')]);
    }

    /** @return list<array{member_id: int, offset: int, length: int}> */
    public function mentions(): array
    {
        return MentionRules::normalize($this->validated()['mentions'] ?? []);
    }
}
