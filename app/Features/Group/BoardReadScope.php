<?php

declare(strict_types=1);

namespace App\Features\Group;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/** The query counterpart of GroupTopicAccess::canViewBoard, which must admit exactly the same boards. */
final class BoardReadScope
{
    /** @param  Builder<GroupTopic>|Builder<GroupEvent>  $query */
    public static function apply(Builder $query, Member $viewer): void
    {
        $query->where(fn ($q) => $q
            ->whereIn('group_id', Group::query()->where('topic_read_access', TopicReadAccess::Everyone)->select('id'))
            ->orWhereIn('group_id', GroupMember::query()->where('member_id', $viewer->getKey())->select('group_id')));
    }
}
