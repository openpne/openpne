<?php

namespace App\Features\Group;

use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;

/**
 * The one answer to which of a group's boards a viewer may open, shared by the group page's boxes and
 * the place's sections.
 */
final class GroupPlace
{
    /** @return array{talk: bool, calendar: bool, todo: bool, topic: bool, event: bool} */
    public static function openSections(Group $group, Member $viewer): array
    {
        return [
            'talk' => Feature::GroupTalk->enabled() && GroupTalkAccess::canView($group, $viewer),
            'calendar' => Feature::GroupCalendar->enabled() && GroupCalendarAccess::canView($group, $viewer),
            'todo' => Feature::GroupTodo->enabled() && GroupTodoAccess::canUse($group, $viewer),
            'topic' => Feature::GroupTopic->enabled() && GroupTopicAccess::canViewBoard($group, $viewer),
            'event' => Feature::GroupEvent->enabled() && GroupEventAccess::canViewBoard($group, $viewer),
        ];
    }

    /** @param  array{talk: bool, calendar: bool, todo: bool, topic: bool, event: bool}  $open  openSections(); an entry of the calendar and a to-do carry no picture */
    public static function hasPhotos(array $open): bool
    {
        return $open['talk'] || $open['topic'] || $open['event'];
    }
}
