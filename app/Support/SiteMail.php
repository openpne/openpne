<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SnsSettingService;

/** Whether this site sends mail at all, which its host decides (OPENPNE_MAIL_ENABLED), not an administrator. */
final class SiteMail
{
    public static function enabled(): bool
    {
        return (bool) config('openpne.mail_enabled');
    }

    /** Whether a person may register with a login ID instead of an address. */
    public static function optionalForMembers(): bool
    {
        return ! self::enabled() || app(SnsSettingService::class)->get(SnsSettingKey::RegisterWithoutEmail);
    }
}
