<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingsScreen;
use App\Filament\Pages\RegistrationSettings;
use App\Support\SnsSettingKey;

final class RegistrationScreen extends SettingsScreen
{
    /** A registration share-locks the mode row while holding the capacity gap, which the first save's inserts can deadlock with. */
    protected const int SAVE_ATTEMPTS = 3;

    public function title(): string
    {
        return __('Registration settings');
    }

    public function fields(): array
    {
        return [
            SettingField::choice(SnsSettingKey::RegistrationMode, [
                'open' => ['label' => __('Anyone can register'), 'description' => __('Anyone may sign up at the registration page; members can also send invitations.')],
                'invite' => ['label' => __('Invite only'), 'description' => __('The registration page is closed; only people a member or an administrator invites can register.')],
                'admin_only' => ['label' => __('Admin invite only'), 'description' => __('Only people an admin invites can register; members cannot send invitations.')],
                'closed' => ['label' => __('Registration closed'), 'description' => __('Registration is suspended; even already-issued invitations cannot be completed, except those to become an administrator.')],
            ]),
            SettingField::toggle(SnsSettingKey::CaptchaEnabled)
                ->help(__('Puts a bot challenge on the registration form, and on login after repeated failures.')),
        ];
    }

    protected function recordedAs(): string
    {
        return RegistrationSettings::class;
    }
}
