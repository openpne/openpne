<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\ClassicAppearance;
use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Gadgets\GadgetLayout;
use App\Services\GadgetService;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Filament\Support\Icons\Heroicon;

/** Which zones each Classic page has. */
final class GadgetLayoutSettings extends SettingsScreen
{
    use ClassicAppearance;

    /** The side banner's layoutD is fixed. */
    private const array SELECTABLE = ['layoutA', 'layoutB', 'layoutC'];

    protected static int $navigationSort = 1;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedRectangleGroup;

    public static function getNavigationLabel(): string
    {
        return __('Gadget layout');
    }

    public static function group(): SettingGroup
    {
        return SettingGroup::GadgetLayout;
    }

    public function sections(): array
    {
        $options = [];
        foreach (self::SELECTABLE as $layout) {
            $options[$layout] = [
                'label' => __('Layout :letter', ['letter' => GadgetLayout::letter($layout)]),
                'description' => implode(', ', array_map(GadgetLayout::zoneLabel(...), GadgetLayout::zones($layout))),
            ];
        }

        return [SettingSection::of(...array_map(
            static fn (SnsSettingKey $key): SettingField => SettingField::choice($key, $options, 'layout'),
            SnsSettingKey::inGroup(SettingGroup::GadgetLayout),
        ))];
    }

    protected function clearCaches(): void
    {
        parent::clearCaches();
        // The layout decides which zones are read.
        app(GadgetService::class)->clearCache();
    }
}
