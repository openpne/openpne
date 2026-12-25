<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Features\Stickers\PictureSticker;
use App\Features\Stickers\StickerLook;
use App\Features\Stickers\WordSticker;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Group;
use App\Models\Sticker;
use Illuminate\Validation\ValidationException;

/** For the form of a comment or a reply, which may be sent as a sticker (docs/internals/stickers.md). */
trait SendsSticker
{
    /**
     * Ask only once the sender is known to be allowed to write there. `$group` is the one whose board it is.
     *
     * @throws ValidationException when it names a picture that cannot be sent here
     */
    public function sticker(?Group $group = null): StickerLook|Sticker|null
    {
        $named = $this->input('sticker');
        if (is_string($named)) {
            $this->session()->flash(HandleInertiaRequests::KEEPS_WRITING, true);
        }
        // A sticker goes alone.
        $carriesMore = $this->file('images', []) !== [] || $this->pollDraft() !== null;

        return PictureSticker::picked($named, $group, $carriesMore)
            ?? WordSticker::lookFor($this->validated('body'), $named, $carriesMore);
    }
}
