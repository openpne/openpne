<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Items\SiteReactions;
use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\Feature;
use App\Support\SettingGroup;

/** A switch for every {@see Feature} (docs/internals/feature-toggles.md). */
final class FeatureSettings extends SettingsScreen
{
    protected static int $navigationSort = 12;

    public static function getNavigationLabel(): string
    {
        return __('Feature settings');
    }

    public static function groups(): array
    {
        return [SettingGroup::Features];
    }

    public function note(): string
    {
        return __('Switch each feature of the site on or off. A feature with a settings page of its own links to it from its switch.');
    }

    public function sections(): array
    {
        return [
            SettingSection::of(...array_map(self::field(...), Feature::cases()))
                ->described(__('The pages of a switched-off feature can no longer be opened, and it disappears from navigation and feeds. Nothing is deleted: switching it back on restores the feature as it was.')),
        ];
    }

    private static function field(Feature $feature): SettingField
    {
        $field = SettingField::toggle($feature->settingKey());

        $screen = match ($feature) {
            Feature::Diary => DiarySettings::class,
            Feature::Timeline => TimelineSettings::class,
            Feature::Group => GroupSettings::class,
            Feature::Reactions => SiteReactions::class,
            Feature::Stickers => StickerSettings::class,
            Feature::Mcp => AiSettings::class,
            default => null,
        };
        if ($screen !== null) {
            $field->leadingTo($screen);
        }

        $parent = $feature->parent();
        if ($parent !== null) {
            $field->partOf($parent->settingKey());
        }

        $help = match (true) {
            $feature === Feature::GroupTools => __('Off until switched on. Members add small screens such as a duty roster or a bill to split to a %community%, and can have their own AI change them or make new ones. A mini app runs shut off from the rest of the site and sees nothing but its own records and the names of the members of the %community%.'),
            $parent !== null => __('Part of :parent. This switch has no effect while :parent is off.', ['parent' => $parent->label()]),
            $feature === Feature::Block => __('Switching it off stops new blocks. Blocks already made stay in effect, and members can still lift their own.'),
            $feature === Feature::UploadFile => __('Off until switched on. Switching it off hides the Files page; URLs already pasted into posts keep working.'),
            $feature === Feature::Stickers => __('Switching it off takes the stickers button away. Stickers already sent stay as they are.'),
            $feature === Feature::Polls => __('Switching it off hides the polls in posts as well. They come back with their votes when it is switched on again.'),
            $feature === Feature::Mcp => __('Members can connect the AI they use, which then reads the site and posts for them. Switching it off stops every AI that is connected; they work again when it is switched on.'),
            default => null,
        };

        return $help === null ? $field : $field->help($help);
    }
}
