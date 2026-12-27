<?php

namespace App\Http\Requests\Member;

use App\Models\Member;
use App\Support\LookBackPosts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLookBackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof Member;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['look_back' => ['required', Rule::enum(LookBackPosts::class)]];
    }

    public function posts(): LookBackPosts
    {
        return LookBackPosts::from((string) $this->validated('look_back'));
    }
}
