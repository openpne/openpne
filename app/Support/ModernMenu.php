<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\NavigationService;
use App\Services\SnsSettingService;
use Illuminate\Support\Str;
use Uri\WhatWg\Url;

/**
 * The Modern menu as an administrator arranged it: the entries of the sidebar and of a phone's menu, with links of the
 * site's own among them, and the tabs of a phone's bottom bar.
 *
 * Stored as JSON, and as nothing while it is as shipped. A section the stored menu does not name, as one an update adds,
 * stands where the shipped order has it. Leaving an entry out is no permission: the page is still read at its address.
 *
 * @phpstan-type Entry array{id: string, shown: bool, label?: string, url?: string, icon?: string}
 * @phpstan-type Menu array{entries: list<Entry>, bar: list<string>}
 */
final class ModernMenu
{
    /** `otherHome` is whichever of the two homes `/` does not serve. Each is an id in resources/js/lib/member-chrome.ts. */
    public const array SECTIONS = ['otherHome', 'diary', 'groups', 'calendar', 'todo', 'timeline', 'friends', 'messages', 'notifications', 'search', 'files', 'settings'];

    /** A tab alone: in the menu the site's name leads there. */
    private const string HOME = 'home';

    /** Never left out: on a phone the menu is the one way to the settings, and on a computer to the notifications. */
    public const array ALWAYS = ['notifications', 'settings'];

    public const array BAR = [self::HOME, 'groups', 'diary', 'notifications'];

    /** A word under each icon still fits at 320 pixels with five. */
    public const int MAX_BAR = 5;

    public const int MAX_LINKS = 10;

    public const int MAX_LABEL = 20;

    /** Names in resources/js/lib/menu-icons.ts. */
    public const array ICONS = ['link', 'book', 'calendar', 'map', 'phone', 'cart', 'help', 'heart'];

    private const string LINK_ID = '/\Alink-[a-z0-9]{1,16}\z/';

    /** @return Menu */
    public static function parse(string $stored): array
    {
        $menu = json_decode($stored, true);

        return self::completed(is_array($menu) ? $menu : []);
    }

    /**
     * Each section once and in reach, each link whole, and in the bar only what there is.
     *
     * @param  array<mixed>  $menu
     * @return Menu
     */
    public static function completed(array $menu): array
    {
        $entries = [];
        $links = 0;
        foreach (is_array($menu['entries'] ?? null) ? $menu['entries'] : [] as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (! is_string($id) || isset($entries[$id])) {
                continue;
            }
            $shown = (bool) ($entry['shown'] ?? true);
            if (in_array($id, self::SECTIONS, true)) {
                $entries[$id] = ['id' => $id, 'shown' => $shown || in_array($id, self::ALWAYS, true)];
            } elseif (self::linkProblem($entry) === null && ++$links <= self::MAX_LINKS) {
                $entries[$id] = ['id' => $id, 'shown' => $shown, 'label' => Str::trim($entry['label']), 'url' => self::inSite($entry['url']), 'icon' => $entry['icon']];
            }
        }
        foreach (self::SECTIONS as $index => $id) {
            if (! isset($entries[$id])) {
                // After the section shipped before it, wherever that stands by now.
                $before = $index === 0 ? false : array_search(self::SECTIONS[$index - 1], array_keys($entries), true);
                $at = $before === false ? 0 : $before + 1;
                $entries = array_slice($entries, 0, $at) + [$id => ['id' => $id, 'shown' => true]] + $entries;
            }
        }
        $bar = is_array($menu['bar'] ?? null) ? array_filter($menu['bar'], static fn (mixed $id): bool => is_string($id) && ($id === self::HOME || isset($entries[$id]))) : self::BAR;

        // A bar with nothing in it would still take its room.
        return ['entries' => array_values($entries), 'bar' => array_slice(array_values(array_unique($bar)), 0, self::MAX_BAR) ?: [self::HOME]];
    }

    /** @param  Menu  $menu */
    public static function encode(array $menu): string
    {
        return $menu === self::completed([]) ? '' : json_encode($menu, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * What is wrong with a link of the site's own, for the administrator; null when it can be used.
     *
     * @param  array<mixed>  $entry
     */
    public static function linkProblem(array $entry): ?string
    {
        $id = $entry['id'] ?? null;
        $label = $entry['label'] ?? null;
        $url = $entry['url'] ?? null;

        return match (true) {
            ! is_string($id) || preg_match(self::LINK_ID, $id) !== 1 || ! in_array($entry['icon'] ?? null, self::ICONS, true) => __('Add the link again.'),
            ! is_string($label) || Str::trim($label) === '' || mb_strlen(Str::trim($label)) > self::MAX_LABEL => __('Give the link a name of up to :max characters.', ['max' => self::MAX_LABEL]),
            ! is_string($url) || strlen($url) > 2048 || ! self::leadsSomewhere(self::inSite($url)) => __('Enter an internal path starting with / or an http(s):// URL.'),
            default => null,
        };
    }

    /** An address of this site as its path, as one pasted from the browser's own bar is, so that it is checked and opens as one. */
    private static function inSite(string $url): string
    {
        if (LinkTarget::of($url)->external) {
            return $url;
        }
        $path = (string) preg_replace('#^\s*https?://[^/?\#]*#i', '', $url);

        return str_starts_with($path, '/') ? $path : '/'.$path;
    }

    private static function leadsSomewhere(string $url): bool
    {
        return NavigationUri::isRenderable($url) && ! str_contains($url, ':id')
            // As a browser reads it: one that it cannot is drawn as a name with nothing to press.
            && (! NavigationUri::isExternal($url) || Url::parse($url) !== null);
    }

    /** Why a link leads nowhere on this site; null when it is drawn. */
    public static function hidden(string $url): ?NavigationHidden
    {
        $url = self::inSite($url);
        // Signing out is a button of the menu itself, not a page.
        if (trim((string) parse_url($url, PHP_URL_PATH), '/') === 'logout' && ! NavigationUri::isExternal($url)) {
            return NavigationHidden::BrokenLink;
        }

        return app(NavigationService::class)->hiddenFrom('secure_global', $url);
    }

    /**
     * For the member pages: without a link that leads nowhere, as one to a feature that is off.
     *
     * @return Menu
     */
    public static function forPages(): array
    {
        $menu = self::parse((string) app(SnsSettingService::class)->get(SnsSettingKey::ModernMenu));
        $menu['entries'] = array_values(array_filter($menu['entries'], static fn (array $entry): bool => ! isset($entry['url']) || self::hidden($entry['url']) === null));

        return $menu;
    }
}
