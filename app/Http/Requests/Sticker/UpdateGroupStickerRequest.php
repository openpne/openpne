<?php

declare(strict_types=1);

namespace App\Http\Requests\Sticker;

use App\Features\Stickers\PictureSticker;
use Illuminate\Foundation\Http\FormRequest;

/** Each control of a row sends its own field alone. */
class UpdateGroupStickerRequest extends FormRequest
{
    /** One line, since it becomes a message's words. */
    protected const NAME = ['string', 'max:'.PictureSticker::MAX_NAME, 'not_regex:/\R/u'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['sometimes', 'required', ...self::NAME], 'is_enabled' => ['sometimes', 'required', 'boolean']];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => __('Name'), 'image' => __('Image')];
    }
}
