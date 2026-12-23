<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\HiddenWhenModernOnly;
use App\Filament\Concerns\PhoneSurfaceSubheading;
use App\Filament\Forms\Components\GadgetLayoutPicker;
use App\Filament\Support\SettingGroupPage;
use App\Services\GadgetService;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Pick the Classic layout (which zones are active) per page. The choice is a SnsSettingKey in the
 * GadgetLayout group, stored in sns_settings; saving clears both the settings cache and the gadget
 * cache (the active layout decides which zones GadgetService renders).
 */
class GadgetLayoutSettings extends SettingGroupPage
{
    use HiddenWhenModernOnly;
    use PhoneSurfaceSubheading;

    protected static ?int $navigationSort = 1;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedRectangleGroup;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Appearance (Classic)');
    }

    public static function getNavigationLabel(): string
    {
        return __('Gadget layout');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Gadget layout');
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::GadgetLayout;
    }

    protected function formComponents(): array
    {
        return [$this->buildSection()];
    }

    protected function clearCaches(): void
    {
        parent::clearCaches();
        app(GadgetService::class)->clearCache();
    }

    private function buildSection(): Section
    {
        $fields = [];
        foreach (SnsSettingKey::inGroup(SettingGroup::GadgetLayout) as $key) {
            $fields[] = GadgetLayoutPicker::make($key->value)
                ->label($key->label())
                ->required()
                ->rules(['in:'.implode(',', GadgetLayoutPicker::SELECTABLE)]);
        }

        return Section::make()->schema($fields);
    }
}
