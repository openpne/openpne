<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Members\InviteMembers;
use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\SettingGroup;
use App\Support\SiteMail;
use App\Support\SnsSettingKey;

final class RegistrationSettings extends SettingsScreen
{
    /** A registration share-locks the mode row while holding the capacity gap, which the first save's inserts can deadlock with. */
    protected const int SAVE_ATTEMPTS = 3;

    protected static int $navigationSort = 1;

    public static function getNavigationGroup(): string
    {
        return __('Registration and members');
    }

    public static function getNavigationLabel(): string
    {
        return __('Registration settings');
    }

    public static function groups(): array
    {
        return [SettingGroup::Auth];
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::choice(SnsSettingKey::RegistrationMode, [
                    'open' => ['label' => __('Anyone can register'), 'description' => SiteMail::enabled() ? __('Anyone may sign up at the registration page; members can also send invitations.') : __('This needs mail to confirm an address. This site sends none, so it works as "Invite only".')],
                    'invite' => ['label' => __('Invite only'), 'description' => __('The registration page is closed; only people a member or an administrator invites can register.')],
                    'admin_only' => ['label' => __('Admin invite only'), 'description' => SiteMail::enabled() ? __('Only people an admin invites can register; members cannot send invitations.') : __('Only an administrator can make an invite link.')],
                    'closed' => ['label' => __('Registration closed'), 'description' => __('Registration is suspended; even already-issued invitations cannot be completed, except those to become an administrator.')],
                ]),
                SettingField::toggle(SnsSettingKey::CaptchaEnabled)
                    ->help(__('Puts a bot challenge on the registration form, and on login after repeated failures.')),
                // Without mail there is no other way, whatever the setting says.
                ...SiteMail::enabled() ? [SettingField::toggle(SnsSettingKey::RegisterWithoutEmail)
                    ->help(__('Members can make an invite link that registers a person without an email address, with a login ID. Such a person sets a new password with a code they keep on paper or with a %friend% who helps, or asks whoever runs the server.'))] : [],
            ),
        ];
    }

    public function links(): array
    {
        return [InviteMembers::class];
    }
}
