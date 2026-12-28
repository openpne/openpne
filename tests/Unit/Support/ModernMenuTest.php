<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\ModernMenu;
use Tests\TestCase;

class ModernMenuTest extends TestCase
{
    private const array LINK = ['id' => 'link-a1', 'shown' => true, 'label' => 'Rules', 'url' => '/userAgreement', 'icon' => 'link'];

    /** @param  array<mixed>  $menu */
    private static function read(array $menu): array
    {
        return ModernMenu::parse((string) json_encode($menu));
    }

    public function test_nothing_stored_is_the_shipped_menu_and_is_stored_as_nothing(): void
    {
        foreach (['', 'null', '3', '{', '[]', '{"entries":3,"bar":"x"}'] as $stored) {
            $menu = ModernMenu::parse($stored);
            $this->assertSame(ModernMenu::SECTIONS, array_column($menu['entries'], 'id'), $stored);
            $this->assertSame(ModernMenu::BAR, $menu['bar'], $stored);
            $this->assertSame('', ModernMenu::encode($menu), $stored);
        }
    }

    public function test_an_arranged_menu_comes_back_as_stored(): void
    {
        $menu = ModernMenu::completed(['entries' => [['id' => 'groups', 'shown' => true], self::LINK, ['id' => 'diary', 'shown' => false]], 'bar' => ['link-a1', 'groups']]);

        $this->assertSame($menu, ModernMenu::parse(ModernMenu::encode($menu)));
        $this->assertSame(['link-a1', 'groups'], $menu['bar']);
        $this->assertFalse(array_column($menu['entries'], 'shown', 'id')['diary']);
    }

    /** On a phone nothing else leads to either. */
    public function test_the_notifications_and_the_settings_cannot_be_left_out(): void
    {
        $shown = array_column(self::read(['entries' => array_map(static fn (string $id): array => ['id' => $id, 'shown' => false], ModernMenu::SECTIONS)])['entries'], 'shown', 'id');

        $this->assertSame(['notifications', 'settings'], array_keys(array_filter($shown)));
    }

    /** As after an update that added one. */
    public function test_a_section_the_stored_menu_does_not_name_follows_the_one_it_ships_after(): void
    {
        $ids = array_values(array_diff(['settings', 'timeline', 'groups', 'diary', 'otherHome', 'friends', 'messages', 'notifications', 'search', 'files'], ['calendar', 'todo']));
        $menu = self::read(['entries' => array_map(static fn (string $id): array => ['id' => $id, 'shown' => true], $ids), 'bar' => []]);

        $this->assertSame(['settings', 'timeline', 'groups', 'calendar', 'todo', 'diary'], array_slice(array_column($menu['entries'], 'id'), 0, 6));
        $this->assertSame(['home'], $menu['bar']);
    }

    public function test_what_cannot_be_used_is_dropped(): void
    {
        $menu = self::read([
            'entries' => [self::LINK, self::LINK, ['id' => 'gone'], 'x', [...self::LINK, 'id' => 'link-b', 'url' => 'javascript:alert(1)'], [...self::LINK, 'id' => 'link-c', 'label' => ' '], [...self::LINK, 'id' => ['x']]],
            'bar' => ['gone', 'link-a1', 'link-a1', 3, 'search', 'files', 'diary', 'home', 'groups'],
        ]);

        $this->assertSame(['link-a1', ...ModernMenu::SECTIONS], collect($menu['entries'])->pluck('id')->sortBy(static fn (string $id): int => $id === 'link-a1' ? -1 : (int) array_search($id, ModernMenu::SECTIONS, true))->values()->all());
        $this->assertSame(['link-a1', 'search', 'files', 'diary', 'home'], $menu['bar']);
    }

    /** One missing there would be a row in the look editor that does nothing. */
    public function test_every_section_and_icon_is_one_the_pages_draw(): void
    {
        $js = dirname(__DIR__, 3).'/resources/js/lib';
        foreach (ModernMenu::SECTIONS as $id) {
            $this->assertStringContainsString("id: '{$id}'", (string) file_get_contents("{$js}/member-chrome.ts"));
        }
        foreach (ModernMenu::ICONS as $icon) {
            $this->assertStringContainsString("    {$icon}: {", (string) file_get_contents("{$js}/menu-icons.ts"));
        }
    }
}
