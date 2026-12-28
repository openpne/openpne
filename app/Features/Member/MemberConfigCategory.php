<?php

namespace App\Features\Member;

use App\Support\SurfaceResolver;

/**
 * Keys mirror the OpenPNE 3 `member_config.yml` category keys, which the URLs carry. `Ai`, `Passkey`,
 * `ExternalAccounts`, `Mfa`, `PasswordHelp`, `RecoveryCodes`, `Devices`, `Email` and `Withdrawal` are new, with no OpenPNE 3 category.
 */
enum MemberConfigCategory: string
{
    case Diary = 'diary';
    case PublicFlag = 'publicFlag';
    /** A row in the menu only: its URL redirects to the block list, a screen of its own. */
    case AccessBlock = 'accessBlock';
    case Language = 'language';
    case General = 'general';
    // OpenPNE 3's member/configNotification, on sites that carried the notification extension.
    case Notification = 'notification';
    case Ai = 'ai';
    case Passkey = 'passkey';
    case ExternalAccounts = 'externalAccounts';
    case Password = 'password';
    case PasswordHelp = 'passwordHelp';
    case Mfa = 'mfa';
    case RecoveryCodes = 'recoveryCodes';
    case Devices = 'devices';
    case Email = 'email';
    case Withdrawal = 'withdrawal';

    /** For a mail, opened on whichever surface: Modern's page does not exist where only Classic is served. */
    public static function passwordUrl(): string
    {
        return SurfaceResolver::modernAvailable()
            ? route('member.config.password.edit')
            : route('member.config', ['category' => self::Password->value]);
    }

    public function caption(): string
    {
        return match ($this) {
            self::Diary => __('%Diary%'),
            self::PublicFlag => __('Privacy'),
            self::AccessBlock => __('Access block'),
            self::Language => __('Language'),
            self::General => __('General'),
            self::Notification => __('Notifications'),
            self::Ai => __('AI'),
            self::Passkey => __('Passkeys'),
            self::ExternalAccounts => __('External accounts'),
            self::Password => __('Password'),
            self::PasswordHelp => __('If you forget your password'),
            self::Mfa => __('Authenticator app'),
            self::RecoveryCodes => __('Recovery codes'),
            self::Devices => __('Logged-in devices'),
            self::Email => __('Email address'),
            self::Withdrawal => __('Account withdrawal'),
        };
    }
}
