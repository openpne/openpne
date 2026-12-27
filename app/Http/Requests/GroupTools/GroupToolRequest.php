<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupTools;

use App\Features\GroupTools\MiniAppSamples;
use App\Rules\MaxBytes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GroupToolRequest extends FormRequest
{
    public const HTML_MAX_BYTES = 200_000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'sample' => ['nullable', 'string', Rule::in(MiniAppSamples::keys())],
            'html' => ['required', 'string', new MaxBytes(self::HTML_MAX_BYTES)],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => __('Name'), 'html' => __('The HTML')];
    }
}
