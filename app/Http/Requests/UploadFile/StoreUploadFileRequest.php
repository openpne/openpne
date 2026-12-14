<?php

namespace App\Http\Requests\UploadFile;

use App\Rules\PostUpload;
use Illuminate\Foundation\Http\FormRequest;

class StoreUploadFileRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', new PostUpload(__('File'))],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['file' => __('File')];
    }
}
