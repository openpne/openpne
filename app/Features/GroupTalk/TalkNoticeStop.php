<?php

declare(strict_types=1);

namespace App\Features\GroupTalk;

/** Why a notice of a talk message does not arrive some way (TalkNoticeForecast). */
enum TalkNoticeStop: string
{
    /** The room is set to nothing. */
    case RoomNone = 'room_none';

    /** The room is set to mentions and replies, and this is neither. */
    case RoomMentions = 'room_mentions';

    /** Off in the member's own notification settings, or never turned on there. */
    case Setting = 'setting';

    /** The administrator turned this mail off. */
    case MailTemplate = 'mail_template';

    case NoAddress = 'no_address';

    /** The site has no such channel, so there is nothing to explain to a member. */
    case NotOffered = 'not_offered';

    case PushPaused = 'push_paused';

    case NoDevice = 'no_device';
}
