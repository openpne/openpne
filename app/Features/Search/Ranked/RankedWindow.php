<?php

declare(strict_types=1);

namespace App\Features\Search\Ranked;

/**
 * The best of a window's rows for some words: the more of the words and the rarer they are, the higher; the newest first
 * among equals. A word also counts, for less, where it stands beside the row: in the talk around a message, or in the
 * comments on an entry.
 */
final class RankedWindow
{
    private const float BESIDE = 0.6;

    /**
     * @param  list<object{id: int, text: string, beside?: string, room?: int, at?: string}>  $rows  newest first
     * @param  list<array<string, float>>  $units  {@see SearchWords::units()}
     * @return list<int> ids, the best first
     */
    public static function best(array $rows, array $units, int $limit, bool $talk): array
    {
        $count = count($rows);
        if ($count === 0 || $units === []) {
            return [];
        }

        $text = self::joined(array_column($rows, 'text'));
        $beside = $talk ? null : self::joined(array_map(fn (object $row): string => $row->beside ?? '', $rows));
        $around = $talk ? self::around($rows) : [];

        $scores = $own = [];
        foreach ($units as $unit) {
            $met = $text->met($unit);
            $weight = log(1 + ($count - max(1, count($met)) + 0.5) / (max(1, count($met)) + 0.5));
            $near = $beside?->met($unit) ?? [];
            if ($talk) {
                foreach ($met as $row => $strength) {
                    foreach ($around[$row] as $other) {
                        $near[$other] = max($near[$other] ?? 0, $strength);
                    }
                }
            } else {
                $own += $near;
            }
            $own += $met;
            foreach ($near as $row => $strength) {
                $met[$row] = max($met[$row] ?? 0, self::BESIDE * $strength);
            }
            foreach ($met as $row => $strength) {
                $scores[$row] = ($scores[$row] ?? 0) + $weight * $strength;
            }
        }

        $scores = array_map(fn (float $score): float => round($score, 6), array_intersect_key($scores, $own));
        ksort($scores);
        arsort($scores);

        $ids = $hidden = [];
        foreach ($scores as $row => $score) {
            if (isset($hidden[$row])) {
                continue;
            }
            $ids[] = (int) $rows[$row]->id;
            if (count($ids) === $limit) {
                break;
            }
            // One result for one stretch of talk: opening it shows the messages around it.
            foreach ($around[$row] ?? [] as $other) {
                $hidden[$other] = true;
            }
        }

        return $ids;
    }

    /** @param  list<string>  $texts */
    private static function joined(array $texts): JoinedTexts
    {
        return new JoinedTexts($texts);
    }

    /**
     * The three messages before and after each in its talk, within the hour.
     *
     * @param  list<object>  $rows
     * @return list<list<int>>
     */
    private static function around(array $rows): array
    {
        $rooms = $around = [];
        foreach ($rows as $i => $row) {
            $around[$i] = [];
            $time = strtotime($row->at);
            $room = &$rooms[$row->room];
            $room ??= [];
            foreach ($room as [$other, $at]) {
                if ($at - $time <= 3600) {
                    $around[$i][] = $other;
                    $around[$other][] = $i;
                }
            }
            $room[] = [$i, $time];
            if (count($room) > 3) {
                array_shift($room);
            }
            unset($room);
        }

        return $around;
    }
}
