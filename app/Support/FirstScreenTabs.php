<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/** The bottom tabs of a first screen, as bottomNavSections() in resources/js/lib/member-chrome.ts lists them. */
final class FirstScreenTabs
{
    /** Label, address, where it is active, icon, and the unit that owns it. */
    private const array SECTIONS = [
        'diary' => ['%Diaries%', '/diary/list', ['/diary'], 'book-open', Feature::Diary],
        'groups' => ['%Communities%', '/groups/mine', ['/groups', '/topics', '/events'], 'users', Feature::Group],
        'calendar' => ['Calendar', '/calendar', ['/calendar'], 'calendar-range', Feature::GroupCalendar],
        'timeline' => ['%Activity%', '/timeline', ['/timeline'], 'activity', Feature::Timeline],
        'friends' => ['%Friends%', '/friend/list', ['/friend'], 'circle-user-round', Feature::Friend],
        'messages' => ['Messages', '/messages', ['/message'], 'mail', Feature::DirectMessage],
        'notifications' => ['Notifications', '/notifications', ['/notifications'], 'bell', null],
        'search' => ['Search', '/search', ['/search', '/member/search'], 'search', null],
        'files' => ['Files', '/files', ['/files'], 'folder-open', Feature::UploadFile],
        'settings' => ['Settings', '/member/config', ['/member/config'], 'settings', null],
    ];

    /** For a link of the site's own, by the names of ModernMenu::ICONS. */
    private const array LINK_ICONS = [
        'link' => 'link-horizontal',
        'book' => 'book-bookmark',
        'calendar' => 'calendar-heart',
        'map' => 'map-pin',
        'phone' => 'phone',
        'cart' => 'shopping-cart',
        'help' => 'circle-question-mark',
        'heart' => 'heart',
    ];

    /**
     * @param  array<string, mixed>  $props
     * @return list<array{id: string, label: string, href: string, icon: string, active: bool, link: bool}>
     */
    public static function of(array $props, string $path): array
    {
        $links = array_column(array_filter($props['menu']['entries'] ?? [], static fn (array $entry): bool => isset($entry['url'])), null, 'id');
        $tabs = [];
        foreach ($props['menu']['bar'] ?? ModernMenu::BAR as $id) {
            $tab = isset($links[$id])
                ? ['id' => $id, 'label' => $links[$id]['label'], 'href' => $links[$id]['url'], 'icon' => self::LINK_ICONS[$links[$id]['icon'] ?? 'link'] ?? 'link-horizontal', 'active' => false, 'link' => true]
                : self::section($id, $props, $path);
            if ($tab !== null) {
                $tabs[] = $tab;
            }
        }

        return $tabs ?: [self::home($props, $path)];
    }

    /**
     * @param  array<string, mixed>  $props
     * @return ?array{id: string, label: string, href: string, icon: string, active: bool, link: bool}
     */
    private static function section(string $id, array $props, string $path): ?array
    {
        if ($id === 'home') {
            return self::home($props, $path);
        }
        if ($id === 'otherHome') {
            return $props['modernHome'] === 'whats_new'
                ? self::tab($id, 'What happened', '/home/latest', ['/home/'], 'newspaper', $path)
                : self::tab($id, "What's new", '/dashboard', ['/dashboard'], 'rss', $path);
        }
        [$label, $href, $match, $icon, $feature] = self::SECTIONS[$id] ?? [null, '', [], '', null];

        return $label === null || ($feature !== null && ! ($props['enabledFeatures'][$feature->value] ?? false))
            ? null
            : self::tab($id, $label, $href, $match, $icon, $path);
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array{id: string, label: string, href: string, icon: string, active: bool, link: bool}
     */
    private static function home(array $props, string $path): array
    {
        $tab = self::tab('home', 'Home', '/', [$props['modernHome'] === 'whats_new' ? '/dashboard' : '/home/'], 'house', $path);

        return ['active' => $tab['active'] || $path === '/'] + $tab;
    }

    /**
     * @param  list<string>  $match
     * @return array{id: string, label: string, href: string, icon: string, active: bool, link: bool}
     */
    private static function tab(string $id, string $label, string $href, array $match, string $icon, string $path): array
    {
        return ['id' => $id, 'label' => __($label), 'href' => $href, 'icon' => $icon, 'active' => Str::startsWith($path, $match), 'link' => false];
    }
}
