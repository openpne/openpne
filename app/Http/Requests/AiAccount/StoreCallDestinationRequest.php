<?php

declare(strict_types=1);

namespace App\Http\Requests\AiAccount;

use App\Features\AiAccount\Calls\CallSender;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Models\Member;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCallDestinationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof Member;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $task = $this->input('kind') === DestinationKind::ClaudeTask->value;

        return [
            'kind' => ['required', Rule::in(array_column(DestinationKind::ownersOwn(), 'value'))],
            'url' => ['required', 'string', 'max:2048', 'starts_with:https://', function (string $name, mixed $value, Closure $fail) use ($task): void {
                if ($task && ! CallSender::isClaudeTask((string) $value)) {
                    $fail(__('This is not the address of a Claude task. Copy the one shown with its API trigger.'));
                }
            }],
            'token' => [Rule::requiredIf($task), 'nullable', 'string', 'max:500', 'regex:/\A[\x21-\x7e]+\z/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['url.starts_with' => __('Enter an address that starts with https://.')];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['url' => __('Address'), 'token' => __('Token')];
    }
}
