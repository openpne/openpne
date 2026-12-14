<?php

namespace App\Upgrade\Steps;

use App\Notifications\Settings\NotificationKind;

class DirectMessageNewMailSettingUpgrade extends DirectMessageMailSettingUpgrade
{
    public function kind(): NotificationKind
    {
        return NotificationKind::DirectMessageNew;
    }
}
