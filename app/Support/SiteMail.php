<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SnsSettingService;

/** Whether this site sends mail at all, which its host decides (OPENPNE_MAIL_ENABLED), not an administrator. */
final class SiteMail
{
    public const string ENV = 'OPENPNE_MAIL_ENABLED';

    public static function enabled(): bool
    {
        return (bool) config('openpne.mail_enabled');
    }

    /** Off for every value that does not clearly say on, since a mail sent by mistake cannot be taken back. */
    public static function saysOn(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Settings kept by `php artisan optimize` hold what the variable was then, and a change of the server's environment
     * drops no cache. While they are in use `.env` is not read, so this is the environment itself.
     */
    public static function obeyServer(): void
    {
        $value = env(self::ENV);
        if ($value !== null && ! self::saysOn($value) && self::enabled()) {
            config(['openpne.mail_enabled' => false, 'mail.default' => 'array']);
        }
    }

    /** Whether a person may register with a login ID instead of an address. */
    public static function optionalForMembers(): bool
    {
        return ! self::enabled() || app(SnsSettingService::class)->get(SnsSettingKey::RegisterWithoutEmail);
    }
}
