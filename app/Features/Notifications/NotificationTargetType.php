<?php

declare(strict_types=1);

namespace App\Features\Notifications;

enum NotificationTargetType
{
    case FriendRequests;
    case Member;
    case DirectMessage;
    case Diary;
    case Topic;
    case Event;
    case Group;
    case GroupJoinRequests;
    case TalkMessage;
    case TalkRoom;
    /** A group's to-dos, by the group's id. */
    case Todos;
    case TimelinePost;
    case AiAccounts;
    case OwnProfileForm;
    case Settings;
    case AdminPanel;
}
