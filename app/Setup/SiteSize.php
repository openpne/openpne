<?php

declare(strict_types=1);

namespace App\Setup;

use App\Features\GroupTalk\GroupTalkNotifyMode;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;

/** How many people a new site is for, which decides what it starts with (docs/internals/notifications.md, "The per-member catalog"). */
enum SiteSize: string
{
    case Small = 'small';

    case Large = 'large';

    public static function startedWith(SnsSettingService $settings): self
    {
        return $settings->get(SnsSettingKey::GroupTalkNotifyDefault) === GroupTalkNotifyMode::All->value ? self::Small : self::Large;
    }

    /** @return bool false where the site has members, whose administrator decides from then on */
    public function start(SnsSettingService $settings): bool
    {
        if (Member::query()->exists()) {
            return false;
        }
        $settings->put(SnsSettingKey::GroupTalkNotifyDefault, match ($this) {
            self::Small => GroupTalkNotifyMode::All->value,
            self::Large => GroupTalkNotifyMode::Mentions->value,
        });

        return true;
    }
}
