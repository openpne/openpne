<?php

namespace App\Http\Requests\DirectMessage;

use Illuminate\Foundation\Http\FormRequest;

class DeleteConversationRequest extends FormRequest
{
    /**
     * The id of the newest message the member's screen held, or null when it held none. The field has
     * to be there: a request that does not say what was seen would take a message that arrived a
     * moment ago with the rest, unread and with no way back.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'messageId' => ['present', 'nullable', 'integer', 'min:1'],
        ];
    }
}
