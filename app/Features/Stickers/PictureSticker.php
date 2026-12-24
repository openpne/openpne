<?php

declare(strict_types=1);

namespace App\Features\Stickers;

use App\Files\FileOwners;
use App\Files\ImageLadder;
use App\Models\Group;
use App\Models\Sticker;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/** A registered picture sent as a sticker: the message keeps its name as the body, and points at it (docs/internals/stickers.md, "Pictures"). */
final class PictureSticker
{
    /** Code points; also what a screen reader says and what every place without pictures shows. */
    public const MAX_NAME = 20;

    /** Every one offered travels with the talk page, and a group's come from members. */
    public const MAX_PER_GROUP = 30;

    /** What a composer sends in the place of a look. */
    private const TOKEN = '/\Apicture:([1-9][0-9]{0,17})\z/';

    /**
     * The picture a send names, or null where it names none. Refused rather than sent as its name, unlike a look:
     * nobody typed the name. Ask only once the sender is known to be allowed to write there.
     *
     * @throws ValidationException when the picture is no longer offered here, or a file rides along
     */
    public static function picked(mixed $sticker, ?Group $group, bool $hasAttachments): ?Sticker
    {
        if (! is_string($sticker) || preg_match(self::TOKEN, $sticker, $matches) !== 1) {
            return null;
        }

        $picture = $hasAttachments || ! Feature::Stickers->enabled()
            ? null
            : self::usable($group)->with('file')->find((int) $matches[1]);

        return $picture ?? throw self::unusable();
    }

    /**
     * Keeps the picked row in place until the message that points at it is in, so ask inside that insert's transaction.
     *
     * @throws ValidationException when it was deleted since it was picked
     */
    public static function hold(Sticker $sticker): void
    {
        if (Sticker::whereKey($sticker->getKey())->sharedLock()->value('id') === null) {
            throw self::unusable();
        }
    }

    /**
     * The pictures a composer offers, in order.
     *
     * @return array{site: list<array{id: int, name: string, imageUrl: string}>, group: list<array{id: int, name: string, imageUrl: string}>}
     */
    public static function offered(?Group $group): array
    {
        $all = self::usable($group)->with('file')->orderBy('sort_order')->orderBy('id')->get();
        $faces = static fn (bool $ofGroup): array => $all
            ->filter(fn (Sticker $sticker): bool => ($sticker->group_id !== null) === $ofGroup)
            ->map(self::face(...))
            ->values()
            ->all();

        return ['site' => $faces(false), 'group' => $faces(true)];
    }

    /** @return array{id: int, name: string, imageUrl: string} */
    public static function face(Sticker $sticker): array
    {
        self::noteOwner($sticker);

        return [
            'id' => (int) $sticker->getKey(),
            'name' => $sticker->name,
            // Still, whatever was uploaded: a panel of moving pictures would hide each of them.
            'imageUrl' => $sticker->file?->thumbnailUrl(180, 180) ?? '',
        ];
    }

    /**
     * What a message row draws; null for a message that is no picture, or whose picture was deleted since.
     *
     * @return array{fitSources: list<array{url: string, box: int}>, animatedSources: list<array{url: string, box: int}>, width: int|null, height: int|null}|null
     */
    public static function drawn(?Sticker $sticker): ?array
    {
        if ($sticker?->file === null) {
            return null;
        }
        self::noteOwner($sticker);

        return ImageLadder::fitting($sticker->file);
    }

    /** The one still that Classic draws; ask only for a sticker whose file is there. */
    public static function still(Sticker $sticker): string
    {
        self::noteOwner($sticker);

        return $sticker->file->thumbnailUrl(320, 320);
    }

    /** The row in hand is the one FilePolicy would otherwise read again to sign its picture (docs/internals/images.md, "Signing"). */
    private static function noteOwner(Sticker $sticker): void
    {
        app(FileOwners::class)->note($sticker);
    }

    private static function unusable(): ValidationException
    {
        return ValidationException::withMessages(['sticker' => __('This sticker can no longer be used. Reload the page and choose another.')]);
    }

    /** @return Builder<Sticker> */
    private static function usable(?Group $group): Builder
    {
        return Sticker::query()
            ->where('is_enabled', true)
            ->whereNotNull('file_id')
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('group_id')
                ->when($group !== null, fn (Builder $q): Builder => $q->orWhere('group_id', $group->getKey())));
    }
}
