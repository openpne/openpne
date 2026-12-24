<?php

declare(strict_types=1);

namespace App\Admin\Items;

use App\Admin\ClassicAppearance;
use App\Models\Navigation;
use App\Services\NavigationService;
use App\Services\TermService;
use App\Support\NavigationHidden;
use App\Support\NavigationUri;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The menus of the Classic screens. `source_uri` is not shown: it is the upgrade's, and the DOM id's.
 *
 * @extends ItemsScreen<Navigation>
 */
final class Navigations extends ItemsScreen
{
    use ClassicAppearance;

    protected const bool UNPLACED_LAST = true;

    protected static int $navigationSort = 3;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedBars3;

    public static function getNavigationLabel(): string
    {
        return __('Navigation');
    }

    public static function itemLabel(): string
    {
        return __('Navigation item');
    }

    public static function model(): string
    {
        return Navigation::class;
    }

    public static function formPage(): string
    {
        return 'navigation-form';
    }

    /** @return array<string, string> label by stored type, in the order shown; the first two are `#globalNav`, the rest `#localNav` */
    private static function types(): array
    {
        return [
            'secure_global' => __('Global navigation (members)'),
            'insecure_global' => __('Global navigation (guests)'),
            'default' => __('Local navigation (own pages)'),
            'friend' => __('Local navigation (member pages)'),
            'group' => __('Local navigation (%community% pages)'),
        ];
    }

    public function query(): Builder
    {
        return Navigation::query()->with('translations');
    }

    protected function groups(string $tab): array
    {
        return array_map(static fn (string $type, string $label): ItemGroup => new ItemGroup($type, $label), array_keys(self::types()), self::types());
    }

    protected function groupOf(Model $item): string
    {
        return $item->type;
    }

    protected function row(Model $item): ItemRow
    {
        $locale = app()->getLocale();
        $caption = app(TermService::class)->replace($item->getCaption(Navigation::translationLang($locale)) ?: $item->getCaption(), $locale) ?: $item->uri;

        return new ItemRow(
            $caption,
            lines: [$caption === $item->uri ? null : $item->uri],
            problem: match (app(NavigationService::class)->hiddenFrom($item->type, $item->uri)) {
                NavigationHidden::BrokenLink => __('Not shown: fix the link'),
                NavigationHidden::FeatureOff => __('Not shown: the feature is off'),
                null => null,
            },
        );
    }

    protected function values(Model $item): array
    {
        return [
            'type' => $item->type ?? '',
            'uri' => $item->uri ?? '',
            'caption_ja' => $item->getCaption('ja_JP'),
            'caption_en' => $item->getCaption('en'),
        ];
    }

    protected function formProps(Model $item): array
    {
        return ['types' => array_map(static fn (string $type, string $label): array => ['value' => $type, 'label' => $label], array_keys(self::types()), self::types())];
    }

    public function rules(Model $item, array $values): array
    {
        return [
            'type' => ['required', 'string', Rule::in(array_keys(self::types()))],
            'uri' => ['required', 'string', 'max:2048', self::refuse(static fn (string $uri): ?string => match (true) {
                ! NavigationUri::isRenderable($uri) => __('Enter an internal path starting with / or an http(s):// URL.'),
                str_contains($uri, ':id') && ! in_array($values['type'], ['friend', 'group'], true) => __('The :id placeholder is only allowed in member and %community% navigation.'),
                default => null,
            })],
            'caption_ja' => ['required', 'string', 'max:255'],
            'caption_en' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'type' => __('Type'),
            'uri' => __('Link URL'),
            'caption_ja' => __('Caption (Japanese)'),
            'caption_en' => __('Caption (English)'),
        ];
    }

    public function save(Model $item, array $values, array $changed): void
    {
        DB::transaction(function () use ($item, $values): void {
            $item->fill(['type' => $values['type'], 'uri' => $values['uri']]);
            if ($item->isDirty('type')) {
                $item->sort_order = $this->lastPlace();
            }
            $item->save();
            $item->setTranslation('ja_JP', $values['caption_ja']);
            // A blank caption must not leave the one before it.
            (string) $values['caption_en'] === ''
                ? $item->translations()->where('lang', 'en')->delete()
                : $item->setTranslation('en', $values['caption_en']);
        });
    }

    public function clearCaches(): void
    {
        app(NavigationService::class)->clearCache();
    }
}
