<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Features\GroupTalk\GroupTalkNotifyMode;
use App\Filament\Resources\GroupCategories\GroupCategoryResource;
use App\Support\ModernGroupList;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use Filament\Support\Icons\Heroicon;

/** The talk default is a default, not a policy: a member's own choice overrides it (docs/internals/notifications.md). */
final class GroupSettings extends SettingsScreen
{
    protected static int $navigationSort = 15;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    public static function getNavigationLabel(): string
    {
        return __('%Community% settings');
    }

    public static function groups(): array
    {
        return [SettingGroup::GroupTalk, SettingGroup::GroupBoard];
    }

    /** Where a look is not served its settings are neither shown nor saved, so what is stored survives a later change of the mode. */
    public function sections(): array
    {
        $modes = [];
        foreach (GroupTalkNotifyMode::cases() as $mode) {
            $modes[$mode->value] = ['label' => __($mode->label()), 'description' => __($mode->description())];
        }
        $opens = [];
        foreach (ModernGroupList::cases() as $page) {
            $opens[$page->value] = ['label' => __($page->label()), 'description' => __($page->description())];
        }
        $opens = SettingField::choice(SnsSettingKey::ModernGroupList, $opens);
        if (SurfaceResolver::coexists()) {
            $opens = $opens->help(__('Modern only'));
        }
        // Classic-only, and the copy says so only where Modern is served too (docs/internals/classic-compatibility.md).
        $reply = SurfaceResolver::coexists()
            ? __('Classic only: each comment gets a Reply link that quotes its number and author into the comment box.')
            : __('Each comment gets a Reply link that quotes its number and author into the comment box.');

        return [
            SettingSection::of(
                SettingField::choice(SnsSettingKey::GroupTalkNotifyDefault, $modes)
                    ->help(__('This is the default for members who have not decided for themselves.')),
            )->titled(__('Talk')),
            ...(SurfaceResolver::modernAvailable() ? [SettingSection::of($opens)] : []),
            ...(SurfaceResolver::classicAvailable() ? [
                SettingSection::of(
                    SettingField::toggle(SnsSettingKey::GroupTopicCommentReply)->help($reply),
                    SettingField::toggle(SnsSettingKey::GroupEventCommentReply)->help($reply),
                )->titled(__('%Topics% and events')),
            ] : []),
        ];
    }

    public function links(): array
    {
        return [GroupCategoryResource::class];
    }
}
