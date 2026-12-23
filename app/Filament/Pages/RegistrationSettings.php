<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\ScreenLink;
use App\Filament\Support\SettingGroupPage;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * While no `sns_settings` row exists a setting resolves to its fail-closed default (registration
 * invite-only, CAPTCHA on).
 */
class RegistrationSettings extends SettingGroupPage
{
    /** A registration share-locks the mode row while holding the capacity gap, which the first save's inserts can deadlock with. */
    protected const int SAVE_ATTEMPTS = 3;

    protected static ?int $navigationSort = 2;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedLockClosed;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Registration settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Registration settings');
    }

    protected function getHeaderActions(): array
    {
        return [ScreenLink::to(InviteMembers::class)];
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::Auth;
    }

    protected function formComponents(): array
    {
        return [$this->buildSection()];
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Radio::make(SnsSettingKey::RegistrationMode->value)
                    ->label(SnsSettingKey::RegistrationMode->label())
                    ->options([
                        'open' => __('Anyone can register'),
                        'invite' => __('Invite only'),
                        'admin_only' => __('Admin invite only'),
                        'closed' => __('Registration closed'),
                    ])
                    ->descriptions([
                        'open' => __('Anyone may sign up at the registration page; members can also send invitations.'),
                        'invite' => __('The registration page is closed; only people a member or an administrator invites can register.'),
                        'admin_only' => __('Only people an admin invites can register; members cannot send invitations.'),
                        'closed' => __('Registration is suspended; even already-issued invitations cannot be completed, except those to become an administrator.'),
                    ])
                    ->required(),
                Toggle::make(SnsSettingKey::CaptchaEnabled->value)
                    ->label(SnsSettingKey::CaptchaEnabled->label())
                    ->helperText(__('Puts a bot challenge on the registration form, and on login after repeated failures.')),
            ]);
    }
}
