<?php

namespace App\Http\Requests\Member;

use App\Models\Member;
use App\Support\OnThisDayPosts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOnThisDayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof Member;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['on_this_day' => ['required', Rule::enum(OnThisDayPosts::class)]];
    }

    public function posts(): OnThisDayPosts
    {
        return OnThisDayPosts::from((string) $this->validated('on_this_day'));
    }
}
