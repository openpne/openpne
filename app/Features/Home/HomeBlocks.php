<?php

declare(strict_types=1);

namespace App\Features\Home;

use App\Services\SnsSettingService;
use App\Support\ModernHome;
use App\Support\SnsSettingKey;

/**
 * The blocks an administrator may move or leave out on the Modern home. What stands outside the list keeps its
 * place: the notice, what waits for the reader and the first steps lead, the way to other days closes.
 *
 * Stored as `issue:a,b,-c|whats_new:d,e`, a minus for one left out, and nothing for a page as shipped. A block the
 * stored list does not name, as one an update adds, stands where the shipped order has it.
 */
final class HomeBlocks
{
    public const SHIPPED = [
        'issue' => ['joinedEvents', 'birthdays', 'stories', 'talk', 'upcomingEvents', 'newcomers', 'newGroups'],
        'whats_new' => ['joinedEvents', 'friendDiaries', 'diaries', 'commentedDiaries', 'myDiaries', 'groupActivity', 'timeline'],
    ];

    /** @return list<array{id: string, shown: bool}> */
    public static function of(ModernHome $page): array
    {
        return self::parse((string) app(SnsSettingService::class)->get(SnsSettingKey::HomeBlocks))[$page->value];
    }

    /** @return array<string, list<array{id: string, shown: bool}>> by page, every page */
    public static function parse(string $stored): array
    {
        $lists = array_fill_keys(array_keys(self::SHIPPED), []);
        foreach (array_filter(explode('|', $stored)) as $part) {
            [$page, $ids] = [...explode(':', $part, 2), ''];
            $lists[$page] = array_map(
                static fn (string $id): array => ['id' => ltrim($id, '-'), 'shown' => ! str_starts_with($id, '-')],
                array_filter(explode(',', $ids)),
            );
        }

        return self::completed(array_intersect_key($lists, self::SHIPPED));
    }

    /**
     * Each block of the page once: an unknown one is dropped, and one not named put where the shipped order has it.
     *
     * @param  array<string, array<array{id: string, shown: bool|int|string}>>  $lists  by page
     * @return array<string, list<array{id: string, shown: bool}>>
     */
    public static function completed(array $lists): array
    {
        $completed = [];
        foreach ($lists as $page => $list) {
            $shipped = self::SHIPPED[$page];
            $blocks = [];
            foreach ($list as $block) {
                if (in_array($block['id'], $shipped, true)) {
                    $blocks[$block['id']] = ['id' => $block['id'], 'shown' => (bool) $block['shown']];
                }
            }
            foreach ($shipped as $index => $id) {
                if (! isset($blocks[$id])) {
                    $blocks = array_slice($blocks, 0, $index) + [$id => ['id' => $id, 'shown' => true]] + $blocks;
                }
            }
            $completed[$page] = array_values($blocks);
        }

        return $completed;
    }

    /** @param  array<string, list<array{id: string, shown: bool}>>  $blocks */
    public static function encode(array $blocks): string
    {
        $shipped = self::parse('');
        $parts = [];
        foreach ($blocks as $page => $list) {
            if ($list !== $shipped[$page]) {
                $parts[] = $page.':'.implode(',', array_map(static fn (array $block): string => ($block['shown'] ? '' : '-').$block['id'], $list));
            }
        }

        return implode('|', $parts);
    }
}
