<?php

declare(strict_types=1);

namespace App\Http\Requests\Sticker;

use App\Http\Requests\Concerns\PostImageRules;

class StoreGroupStickerRequest extends UpdateGroupStickerRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['required', ...self::NAME], 'image' => ['required', ...PostImageRules::imageRule()]];
    }
}
