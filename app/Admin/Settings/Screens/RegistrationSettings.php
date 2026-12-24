<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Filament\Pages\InviteMembers;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Filament\Support\Icons\Heroicon;

final class RegistrationSettings extends SettingsScreen
{
    /** A registration share-locks the mode row while holding the capacity gap, which the first save's inserts can deadlock with. */
    protected const int SAVE_ATTEMPTS = 3;

    protected static int $navigationSort = 2;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedLockClosed;

    public static function getNavigationLabel(): string
    {
        return __('Registration settings');
    }

    public static function group(): SettingGroup
    {
        return SettingGroup::Auth;
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::choice(SnsSettingKey::RegistrationMode, [
                    'open' => ['label' => __('Anyone can register'), 'description' => __('Anyone may sign up at the registration page; members can also send invitations.')],
                    'invite' => ['label' => __('Invite only'), 'description' => __('The registration page is closed; only people a member or an administrator invites can register.')],
                    'admin_only' => ['label' => __('Admin invite only'), 'description' => __('Only people an admin invites can register; members cannot send invitations.')],
                    'closed' => ['label' => __('Registration closed'), 'description' => __('Registration is suspended; even already-issued invitations cannot be completed, except those to become an administrator.')],
                ]),
                SettingField::toggle(SnsSettingKey::CaptchaEnabled)
                    ->help(__('Puts a bot challenge on the registration form, and on login after repeated failures.')),
            ),
        ];
    }

    public function links(): array
    {
        return [InviteMembers::class];
    }
}
