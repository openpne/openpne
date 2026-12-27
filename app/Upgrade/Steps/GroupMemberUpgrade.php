<?php

namespace App\Upgrade\Steps;

use App\Features\Group\GroupRole;
use App\Upgrade\Column;
use App\Upgrade\SourceRef;
use App\Upgrade\UpgradeStep;

/**
 * OpenPNE 3 `community_member` (is_pre=0, confirmed) → OpenPNE `group_members`; the pending
 * applicants (is_pre=1) go to GroupJoinRequestUpgrade, so a group_members read needs no extra
 * filter. OpenPNE 3 modelled roles as community_member_position rows, recovered by roleExpr(). Its table
 * has no unique key on the pair, so a join sent twice at once left two rows for one membership: the first
 * is copied, with the strongest role any of them holds.
 */
class GroupMemberUpgrade extends UpgradeStep
{
    protected string $source = 'community_member';

    protected string $target = 'group_members';

    public function columns(): array
    {
        return [
            'id' => Column::source('id'),
            'group_id' => Column::source('community_id'),
            'member_id' => Column::source('member_id'),
            'role' => Column::expr($this->roleExpr(), uses: ['community_id', 'member_id']),
            'created_at' => Column::source('created_at'),
            'updated_at' => Column::source('updated_at'),
        ];
    }

    public function filter(): ?string
    {
        // Not a look at each row's twins: OpenPNE 3 has no index on the pair, and a large site would wait for minutes.
        return 'is_pre = 0 AND id IN (SELECT MIN(id) FROM '.SourceRef::table('community_member').' WHERE is_pre = 0 GROUP BY community_id, member_id)';
    }

    public function filterColumns(): array
    {
        return ['id', 'community_id', 'member_id', 'is_pre'];
    }

    /** The registration form joins the default groups one request before it activates. */
    public function memberRefs(): array
    {
        return ['member_id'];
    }

    public function gaps(): array
    {
        return [
            'is_receive_mail_pc' => 'Dropped: superseded by the member-level notification catalog (member_notification_settings, MemberNotificationSettingUpgrade) — community-post mail opt-ins are member-wide there, so this column\'s per-community granularity is not carried.',
            'is_receive_mail_mobile' => 'Mobile (feature-phone) post-notification opt-in; the mobile frontend is out of scope.',
        ];
    }

    /**
     * The talk columns have no OpenPNE 3 source: the read cursor is written by TalkReadCursorBackfill
     * once the messages have landed, and no room starts with a notification choice (docs/internals/group-talk.md, "The cursor is snapshotted, not defaulted").
     * No migrated member is an AI account that could hear its owner.
     */
    public function targetDefaults(): array
    {
        return ['talk_read_at', 'talk_read_message_id', 'talk_notify_level', 'hears_owner'];
    }

    /**
     * community_member_position rows → the role int, strongest first (admin beats sub_admin), else
     * Member — OpenPNE 3 had no position row for a plain member. Built from GroupRole so the mapping
     * cannot drift.
     */
    private function roleExpr(): string
    {
        $ranked = array_filter(
            GroupRole::cases(),
            static fn (GroupRole $role): bool => $role->op3PositionName() !== null,
        );
        usort($ranked, static fn (GroupRole $a, GroupRole $b): int => $b->value <=> $a->value);

        $whens = array_map(
            static fn (GroupRole $role): string => sprintf(
                'WHEN (community_id, member_id) IN (SELECT `held`.`community_id`, `held`.`member_id` FROM %s `p`'
                    .' JOIN %s `held` ON `held`.`id` = `p`.`community_member_id` WHERE `held`.`is_pre` = 0 AND `p`.`name` = \'%s\') THEN %d',
                SourceRef::table('community_member_position'),
                SourceRef::table('community_member'),
                $role->op3PositionName(),
                $role->value,
            ),
            $ranked,
        );

        return 'CASE '.implode(' ', $whens).' ELSE '.GroupRole::Member->value.' END';
    }
}
