<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\PostImageRules;
use Illuminate\Foundation\Http\FormRequest;

class CoverImageRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['cover_image' => ['required', ...PostImageRules::imageRule()]];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['cover_image' => __('Header image')];
    }
}
