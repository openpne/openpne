<?php

declare(strict_types=1);

namespace App\Admin\Content;

use App\Admin\Screen;
use App\Admin\Settings\Screens\DiarySettings;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Request;

/** What members wrote, for moderation: also what an administrator cannot open on the member pages, such as a private diary. */
final class ContentScreen extends Screen
{
    /** The part of the address that names the tab. */
    public const string TAB = 'kind';

    protected static int $navigationSort = 2;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    public static function slug(): string
    {
        return 'posts';
    }

    public static function getNavigationLabel(): string
    {
        return __('Posts');
    }

    public static function getNavigationGroup(): string
    {
        return __('Content');
    }

    /** @param  array<string, int|string>  $query */
    public static function urlFor(ContentKind $kind, array $query = []): string
    {
        return self::getUrl().'?'.http_build_query([self::TAB => $kind->value, ...$query]);
    }

    public function links(): array
    {
        return [DiarySettings::class];
    }

    /** @return array<string, mixed> */
    public function toProps(Request $request): array
    {
        $kind = $request->query(self::TAB);
        $kind = (is_string($kind) ? ContentKind::tryFrom($kind) : null) ?? ContentKind::Diaries;
        $list = new ContentList($kind);

        return [
            ...$this->head(),
            'kind' => $kind->value,
            'tabs' => array_values(array_map(
                static fn (ContentKind $tab): array => ['label' => $tab->label(), 'href' => self::urlFor($tab), 'active' => $tab === $kind],
                // Participants are reached from their event.
                array_filter(ContentKind::cases(), static fn (ContentKind $tab): bool => $tab !== ContentKind::Participants || $tab === $kind),
            )),
            'columns' => $list->columns(),
            'sortable' => $list->sortable(),
            'list' => $list->toProps($request),
        ];
    }
}
