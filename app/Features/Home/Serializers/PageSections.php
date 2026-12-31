<?php

namespace App\Features\Home\Serializers;

use App\Features\Diary\Serializers\DiarySerializer;
use App\Features\Timeline\Serializers\TimelinePostSerializer;
use App\Files\FileOwners;
use App\Files\PostAttachments;
use App\Models\Diary;
use App\Models\Group;
use App\Models\Member;
use App\Models\TimelinePost;
use Illuminate\Support\Collection;

/**
 * The projections the home, member and group pages share: the same React components read all three, so the
 * shape is a contract between the pages rather than a detail of either. Shaping only — every caller
 * has already resolved, under its own clearance, which rows to pass in.
 */
final class PageSections
{
    /**
     * Photos in the grid, and therefore the most parents worth reading per source: one picture each
     * already fills it. 2 leads + 6 squares — the mosaic's rows come out even at this count.
     */
    public const PHOTOS = 8;

    /**
     * The picture grid: every attachment on the given content, newest parent first, capped. Each tile
     * carries the content it came from so it opens there — a picture on these pages is a way back into
     * what it was posted with, not a gallery entry of its own.
     *
     * @param  Collection<int, Diary>  $diaries  images.file eager-loaded by the caller
     * @param  Collection<int, TimelinePost>  $posts
     * @return list<array{source: 'diary'|'timeline', href: string, at: string, image: array}>
     */
    public static function photos(Collection $diaries, Collection $posts): array
    {
        return self::photosFromParents([
            ...$diaries->map(fn (Diary $diary): array => [
                'source' => 'diary',
                'at' => $diary->created_at,
                'id' => $diary->getKey(),
                'href' => "/diary/{$diary->getKey()}",
                'images' => PostAttachments::partition($diary->images)['images']->map([DiarySerializer::class, 'image'])->all(),
            ]),
            ...$posts->map(fn (TimelinePost $post): array => [
                'source' => 'timeline',
                'at' => $post->created_at,
                'id' => $post->getKey(),
                'href' => "/timeline/{$post->getKey()}",
                'images' => PostAttachments::of($post)['images']->map([TimelinePostSerializer::class, 'image'])->all(),
            ]),
        ]);
    }

    /**
     * Parents are ordered (created_at, then id, then source) before the pictures inside one, so the
     * cap always cuts the same tiles. `images` is walked lazily and only as far as the cap reaches,
     * so a caller whose shaping costs something per picture pays only for the tiles shown.
     *
     * @param  list<array{source: string, at: \DateTimeInterface, id: int, href: string, images: iterable<array>}>  $parents
     * @return list<array{source: string, href: string, at: string, image: array}>
     */
    public static function photosFromParents(array $parents): array
    {
        usort($parents, fn (array $a, array $b): int => $b['at'] <=> $a['at']
            ?: $b['id'] <=> $a['id']
            ?: $a['source'] <=> $b['source']);

        $photos = [];
        foreach ($parents as $parent) {
            foreach ($parent['images'] as $image) {
                $photos[] = ['source' => $parent['source'], 'href' => $parent['href'], 'at' => $parent['at']->format(DATE_ATOM), 'image' => $image];

                if (count($photos) === self::PHOTOS) {
                    return $photos;
                }
            }
        }

        return $photos;
    }

    /**
     * The joined-group cards: their tile lays the name over the cover, and a group carries no AI
     * mark, so the faces grid's key for that is left out.
     *
     * @param  Collection<int, Group>  $groups  `image` eager-loaded by ListMemberGroups
     * @return list<array{id: int, name: string, imageUrl: string|null, color: string|null, href: string}>
     */
    public static function groups(Collection $groups): array
    {
        return $groups->map(function (Group $group): array {
            // The row in hand is the one FilePolicy would otherwise read again to sign the image's URL.
            if ($group->image !== null) {
                app(FileOwners::class)->note($group);
            }

            return [
                'id' => $group->getKey(),
                'name' => $group->name,
                'imageUrl' => $group->image?->thumbnailUrl(320, 320, square: true),
                'color' => $group->color?->value,
                'href' => "/groups/{$group->getKey()}",
            ];
        })->values()->all();
    }

    /**
     * The faces grid. Named for what it draws rather than for the relationship: the same grid shows
     * a member's friends on one page and a group's members on another, and the tiles must not tell
     * them apart.
     *
     * @param  Collection<int, Member>  $people  `avatar.file` eager-loaded by the caller's query
     * @return list<array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool, href: string}>
     */
    public static function people(Collection $people): array
    {
        return $people->map(function (Member $person): array {
            // As in groups(): FilePolicy would otherwise read the row again to sign the avatar's URL.
            if ($person->avatar !== null) {
                app(FileOwners::class)->note($person);
            }

            return [
                'id' => $person->getKey(),
                'name' => $person->name,
                'imageUrl' => $person->avatar?->file?->thumbnailUrl(320, 320, square: true),
                'avatarColor' => $person->avatar_color?->hex(),
                'isAi' => $person->isAiAccount(),
                'href' => "/member/{$person->getKey()}",
            ];
        })->values()->all();
    }
}
