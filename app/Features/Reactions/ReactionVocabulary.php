<?php

namespace App\Features\Reactions;

use App\Models\SiteReaction;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Collection;

/** What this site's members may add (docs/internals/reactions.md, "The vocabulary"). */
final class ReactionVocabulary
{
    /** What an OpenPNE 3 opLikePlugin like becomes: the transfer writes this and nothing else. */
    public const LIKE = "\u{1F44D}";

    /** @return list<string> the tokens the add rule takes */
    public static function all(): array
    {
        return self::enabled()->map(fn (SiteReaction $reaction): string => $reaction->token())->values()->all();
    }

    /**
     * What a page offers to add: empty while the reactions unit is off, which every surface reads as
     * "draw no add control". The request rule keeps all(), since the gate closes the write routes.
     *
     * @return list<array{emoji: string, effect: string, face?: array{name: string, color: string|null, textColor: string|null, imageUrl: string|null}}>
     */
    public static function offered(): array
    {
        if (! Feature::Reactions->enabled()) {
            return [];
        }

        return self::enabled()->load('file')->map(fn (SiteReaction $reaction): array => array_filter([
            'emoji' => $reaction->token(),
            'effect' => $reaction->effect->value,
            'face' => $reaction->face(),
        ], static fn (mixed $value): bool => $value !== null))->values()->all();
    }

    /**
     * Give each row its reaction's face, and drop a row whose reaction the site deleted: a press that
     * raced the deletion leaves one that no sweep comes back for.
     *
     * @template TRow of array{emoji: string}
     *
     * @param  list<TRow>  $rows
     * @return list<TRow>
     */
    public static function dress(array $rows): array
    {
        return self::dressAll([$rows])[0];
    }

    /**
     * @template TKey of array-key
     * @template TRow of array{emoji: string}
     *
     * @param  array<TKey, list<TRow>>  $lists
     * @return array<TKey, list<TRow>> for at most two queries, and none where every row is an emoji
     */
    public static function dressAll(array $lists): array
    {
        $ids = [];
        foreach ($lists as $rows) {
            foreach ($rows as $row) {
                if (($id = SiteReaction::idOf($row['emoji'])) !== null) {
                    $ids[$id] = $id;
                }
            }
        }

        if ($ids === []) {
            return $lists;
        }

        $faces = SiteReaction::query()->with('file')->whereKey(array_values($ids))->get()
            ->mapWithKeys(fn (SiteReaction $reaction): array => [$reaction->getKey() => $reaction->face()])
            ->all();

        return array_map(static function (array $rows) use ($faces): array {
            $dressed = [];
            foreach ($rows as $row) {
                $id = SiteReaction::idOf($row['emoji']);
                if ($id === null) {
                    $dressed[] = $row;
                } elseif (isset($faces[$id])) {
                    $dressed[] = $row + ['face' => $faces[$id]];
                }
            }

            return $dressed;
        }, $lists);
    }

    /** @return Collection<int, SiteReaction> */
    private static function enabled(): Collection
    {
        return SiteReaction::query()->where('is_enabled', true)->orderBy('sort_order')->orderBy('id')->get();
    }
}
