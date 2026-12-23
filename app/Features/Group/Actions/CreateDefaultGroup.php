<?php

declare(strict_types=1);

namespace App\Features\Group\Actions;

use App\Features\Group\Data\GroupFormData;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/** The first group everyone joins, with what the member pages' own form starts from. */
class CreateDefaultGroup
{
    public function __construct(private readonly CreateGroup $create, private readonly JoinDefaultGroups $join) {}

    /** Null where the site has a default group by now. */
    public function __invoke(Member $creator, string $name): ?Group
    {
        return DB::transaction(function () use ($creator, $name): ?Group {
            // Pressed in two tabs, the second waits here and then finds the first one's group.
            Member::query()->whereKey($creator->getKey())->lockForUpdate()->first();

            if (Group::query()->where('is_default', true)->exists()) {
                return null;
            }

            $group = ($this->create)($creator, new GroupFormData(
                name: $name,
                description: null,
                registerPolicy: JoinPolicy::Open,
                categoryId: null,
                isJoinNotificationEnabled: true,
                topicReadAccess: TopicReadAccess::Everyone,
                topicPostAuthority: TopicPostAuthority::Members,
            ));
            $group->update(['is_default' => true]);

            // Whoever registered since the page was opened. A locking read, so that it waits for a registration not
            // yet committed, which found no group to join. An AI account does not join on being made either.
            Member::query()->sharedLock()->whereNull('owner_member_id')->whereKeyNot($creator->getKey())->get()
                ->each(fn (Member $member) => ($this->join)($member));

            return $group;
        }, attempts: 3);
    }
}
