<?php

namespace App\Upgrade\Steps;

use App\Notifications\Settings\NotificationKind;

class DirectMessageNewOnlyFriendsMailSettingUpgrade extends DirectMessageMailSettingUpgrade
{
    public function kind(): NotificationKind
    {
        return NotificationKind::DirectMessageNewOnlyFriends;
    }
}
