<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupTools;

use App\Rules\MaxBytes;
use Illuminate\Foundation\Http\FormRequest;

class GroupToolRequest extends FormRequest
{
    public const HTML_MAX_BYTES = 200_000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'html' => ['required', 'string', new MaxBytes(self::HTML_MAX_BYTES)],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => __('Name'), 'html' => __("The AI's answer")];
    }
}
