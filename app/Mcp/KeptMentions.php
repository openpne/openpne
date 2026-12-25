<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\GroupMessage;
use App\Models\TimelinePost;

/**
 * Where the mentions a post holds stand in its edited body. The screen's picker follows each one as the
 * member types; a tool gets only the finished text, so it matches the handles, and where it cannot tell
 * which of several is meant it lets the mention go rather than put it on another member.
 */
final class KeptMentions
{
    /** @return list<array{member_id: int, offset: int, length: int}> */
    public static function in(TimelinePost|GroupMessage $post, string $body): array
    {
        $old = (string) $post->body;
        $byHandle = [];

        foreach ($post->mentions->sortBy('offset') as $mention) {
            $handle = mb_substr($old, (int) $mention->offset, (int) $mention->length);
            $byHandle[$handle][(int) $mention->offset] = (int) $mention->member_id;
        }

        // The longest first, so that "@Ann" is not found inside a standing "@Ann Lee".
        uksort($byHandle, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $kept = $takenBefore = $takenNow = [];

        foreach ($byHandle as $handle => $members) {
            $handle = (string) $handle;
            $length = mb_strlen($handle);
            // What stood around the handle may stand there still: "@花子さん" goes on in letters, as "@花子" of "@花子ら" would not.
            $around = array_map(fn (int $at): array => self::around($old, $at, $length), array_keys($members));
            $before = self::standing($old, $handle, $around, $takenBefore);
            $now = self::standing($body, $handle, $around, $takenNow);

            if (count($before) === count($now)) {
                foreach ($members as $at => $member) {
                    $place = array_search($at, $before, true);
                    if ($place !== false) {
                        $kept[] = ['member_id' => $member, 'offset' => $now[$place], 'length' => $length];
                    }
                }
            } elseif (count($before) === count($members) && count(array_unique($members)) === 1) {
                foreach (array_slice($now, 0, count($members)) as $at) {
                    $kept[] = ['member_id' => reset($members), 'offset' => $at, 'length' => $length];
                }
            }

            foreach ($before as $at) {
                $takenBefore[] = [$at, $at + $length];
            }
            foreach ($now as $at) {
                $takenNow[] = [$at, $at + $length];
            }
        }

        return $kept;
    }

    /**
     * The places where the handle stands as a whole: not the start of a longer name, not inside an address.
     *
     * @param  list<array{0: string, 1: string}>  $around
     * @param  list<array{0: int, 1: int}>  $taken
     * @return list<int>
     */
    private static function standing(string $text, string $handle, array $around, array $taken): array
    {
        $length = mb_strlen($handle);
        $places = [];

        for ($at = mb_strpos($text, $handle); $at !== false; $at = mb_strpos($text, $handle, $at + 1)) {
            [$left, $right] = self::around($text, $at, $length);

            if (array_any($taken, fn (array $range): bool => $at < $range[1] && $range[0] < $at + $length)
                || (preg_match('/[A-Za-z0-9._%+-]/', $left) === 1 && ! in_array($left, array_column($around, 0), true))
                || (preg_match('/[\p{L}\p{M}\p{N}_]/u', $right) === 1 && ! in_array($right, array_column($around, 1), true))) {
                continue;
            }

            $places[] = $at;
        }

        return $places;
    }

    /** @return array{0: string, 1: string} the character before and the one after, '' at an end */
    private static function around(string $text, int $at, int $length): array
    {
        return [$at === 0 ? '' : mb_substr($text, $at - 1, 1), mb_substr($text, $at + $length, 1)];
    }
}
