<?php

namespace Tests\Concerns;

use App\Features\Group\GroupRole;
use App\Features\GroupTalk\TalkNotifyLevel;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Notifications\CommentReason;
use Illuminate\Support\Facades\DB;

trait ShapesAudience
{
    protected function banned(): Member
    {
        return Member::factory()->create(['is_login_rejected' => true]);
    }

    protected function joined(Group $group, ?Member $member = null, GroupRole $role = GroupRole::Member, ?TalkNotifyLevel $level = null): Member
    {
        $member ??= Member::factory()->create();
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
            'role' => $role,
            'talk_notify_level' => $level?->value,
        ]);

        return $member;
    }

    protected function block(Member $blocker, Member $blocked): void
    {
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $blocked->getKey(), 'created_at' => now()]);
    }

    protected function befriend(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }

    /** @return list<int> */
    protected function keys(Member ...$members): array
    {
        $ids = array_map(fn (Member $member): int => (int) $member->getKey(), $members);
        sort($ids);

        return $ids;
    }

    /**
     * @param  iterable<Member|array{0: Member, 1: CommentReason}>  $recipients
     * @return list<int>
     */
    protected function idsOf(iterable $recipients): array
    {
        $ids = [];
        foreach ($recipients as $recipient) {
            $ids[] = (int) ($recipient instanceof Member ? $recipient : $recipient[0])->getKey();
        }
        sort($ids);

        return $ids;
    }

    /**
     * @param  list<array{0: Member, 1: CommentReason}>  $recipients
     * @return list<array{0: int, 1: CommentReason}>
     */
    protected function reasonsOf(array $recipients): array
    {
        $pairs = array_map(fn (array $pair): array => [(int) $pair[0]->getKey(), $pair[1]], $recipients);
        usort($pairs, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $pairs;
    }

    /**
     * What a comment notification's feed rows say was told to whom, once the queue has run. Empties the feed.
     *
     * @param  class-string  $class
     * @return list<array{0: Member, 1: CommentReason}>
     */
    protected function toldInFeed(string $class): array
    {
        $rows = DB::table('notifications')->where('type', $class)->get();
        DB::table('notifications')->delete();

        return $rows->map(fn (object $row): array => [
            Member::query()->findOrFail($row->notifiable_id),
            CommentReason::from(json_decode($row->data, true)['reason']),
        ])->all();
    }
}
