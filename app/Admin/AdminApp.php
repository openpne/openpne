<?php

declare(strict_types=1);

namespace App\Admin;

use App\Admin\AiProposals\ProposalsScreen;
use App\Admin\Content\ContentScreen;
use App\Admin\Dashboard\Dashboard;
use App\Admin\Files\FileListScreen;
use App\Admin\Groups\GroupListScreen;
use App\Admin\Items\ItemsScreen;
use App\Admin\Look\LookScreen;
use App\Admin\Mail\MailTemplateSettings;
use App\Admin\Members\InviteMembers;
use App\Admin\Members\MemberListScreen;
use App\Admin\Operations\OperationHistoryScreen;
use App\Admin\Settings\FormScreen;
use App\Admin\Settings\Screens;
use App\Admin\System\CacheTools;
use App\Admin\System\SiteReportScreen;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The admin screens, an Inertia app of their own (resources/js/admin.tsx), and the sidebar that lists them.
 */
final class AdminApp
{
    /** The sidebar's groups in their order, by translation key (docs/internals/admin-navigation.md). */
    public const GROUPS = ['Members', 'Content', 'Settings', 'Appearance (Classic)', 'System'];

    /** @var list<class-string<Screen>> */
    public const SCREENS = [
        Dashboard::class,
        MemberListScreen::class,
        InviteMembers::class,
        ContentScreen::class,
        FileListScreen::class,
        GroupListScreen::class,
        ProposalsScreen::class,
        OperationHistoryScreen::class,
        ...self::ITEMS,
        LookScreen::class,
        ...self::SETTINGS,
        MailTemplateSettings::class,
        CacheTools::class,
        SiteReportScreen::class,
    ];

    /** @var list<class-string<ItemsScreen>> */
    public const ITEMS = [
        Items\Navigations::class,
        Items\Gadgets::class,
        Items\BannerImages::class,
        Items\Profiles::class,
        Items\GroupCategories::class,
        Items\SiteReactions::class,
        Items\SiteStickers::class,
    ];

    /** @var list<class-string<FormScreen>> */
    public const SETTINGS = [
        Screens\ThemeSettings::class,
        Screens\GadgetLayoutSettings::class,
        Screens\BannerSettings::class,
        Screens\DesignSettings::class,
        Screens\SnsBaseSettings::class,
        Screens\RegistrationSettings::class,
        Screens\MemberPrivacySettings::class,
        Screens\SitePolicySettings::class,
        Screens\TermSettings::class,
        Screens\HtmlInsertionSettings::class,
        Screens\FeatureSettings::class,
        Screens\TimelineSettings::class,
        Screens\DiarySettings::class,
        Screens\GroupSettings::class,
        Screens\StickerSettings::class,
        Screens\ImageSettings::class,
        Screens\LinkCardSettings::class,
        Screens\AiSettings::class,
    ];

    /** @return array<string, class-string<FormScreen>> by the last part of the address */
    public static function settings(): array
    {
        return self::bySlug(self::SETTINGS);
    }

    /** @return array<string, class-string<ItemsScreen>> by the last part of the address */
    public static function items(): array
    {
        return self::bySlug(self::ITEMS);
    }

    /** Whether a request carries settings to store as they are written: to a settings screen or the look editor, or to something under its address. */
    public static function savesSettings(Request $request): bool
    {
        return $request->is('admin/'.LookScreen::slug(), 'admin/'.LookScreen::slug().'/*')
            || $request->isMethod('PUT') && array_any([...self::SETTINGS, MailTemplateSettings::class], static fn (string $screen): bool => $request->is('admin/'.$screen::slug(), 'admin/'.$screen::slug().'/*'));
    }

    /** Whether a URL opens a screen of this app, so that a visit can swap it in. */
    public static function serves(string $url): bool
    {
        $url = (string) strtok($url, '?#');
        $panel = url('/admin');

        return ($url === $panel || str_starts_with($url, $panel.'/')) && self::servesPath(substr($url, strlen($panel)));
    }

    /**
     * Whether a request is this app's to answer: for one of its screens, or for an operation, whose address
     * is under the screen's. By the path alone: behind a proxy the request can read http where links are https.
     */
    public static function answers(Request $request): bool
    {
        return self::servesPath(Str::after('/'.$request->path(), '/admin'))
            || (! $request->isMethod('GET') && array_any(self::SCREENS, static fn (string $screen): bool => $request->is('admin/'.$screen::slug().'/*')));
    }

    /**
     * The sidebar: the way back to the site, the screens above the groups, and the groups in their order, a package's own among them.
     *
     * @return list<array{label: string|null, items: list<array{label: string, url: string, inApp: bool, badge?: int}>}>
     */
    public static function navigation(): array
    {
        $screens = collect(self::SCREENS)
            ->filter(static fn (string $screen): bool => $screen::canAccess())
            ->sortBy(static fn (string $screen): int => $screen::getNavigationSort())
            ->groupBy(static fn (string $screen): string => (string) $screen::getNavigationGroup());
        $added = app(AdminRows::class)->byGroup();
        $own = array_map(__(...), self::GROUPS);
        $ahead = array_diff(array_keys(array_filter($added, static fn (array $group): bool => $group['ahead'])), $own);

        $groups = [['label' => null, 'items' => [['label' => __('Back to the site'), 'url' => url('/'), 'inApp' => false]]]];
        foreach (array_unique(['', ...$ahead, ...$own, ...array_keys($added)]) as $label) {
            $groups[] = [
                'label' => $label === '' ? null : $label,
                'items' => [...$screens->get($label, collect())->map(self::row(...))->values()->all(), ...($added[$label]['items'] ?? [])],
            ];
        }

        return array_values(array_filter($groups, static fn (array $group): bool => $group['items'] !== []));
    }

    /**
     * @param  class-string<Screen>  $screen
     * @return array{label: string, url: string, inApp: bool}
     */
    public static function link(string $screen): array
    {
        return ['label' => $screen::getNavigationLabel(), 'url' => $screen::getUrl(), 'inApp' => true];
    }

    /**
     * @param  class-string<Screen>  $screen
     * @return array{label: string, url: string, inApp: bool, badge?: int}
     */
    private static function row(string $screen): array
    {
        $badge = $screen::badge();

        return [...self::link($screen), ...($badge === 0 ? [] : ['badge' => $badge])];
    }

    /** @param  string  $path  what follows /admin */
    private static function servesPath(string $path): bool
    {
        return array_any(self::SCREENS, static fn (string $screen): bool => $screen::serves(trim($path, '/')));
    }

    /**
     * @template TScreen of Screen
     *
     * @param  list<class-string<TScreen>>  $screens
     * @return array<string, class-string<TScreen>>
     */
    private static function bySlug(array $screens): array
    {
        return array_combine(array_map(static fn (string $screen): string => $screen::slug(), $screens), $screens);
    }
}
