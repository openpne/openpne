<?php

namespace App\Features\GroupTalk;

use App\Features\Group\GroupMembership;
use App\Features\Post\PostAccess;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

final readonly class GroupTalkPermissions
{
    private function __construct(
        public Member $member,
        public bool $canPost,
        public bool $canManage,
        private Group $group,
    ) {}

    public static function for(Group $group, Member $member): self
    {
        $role = GroupMembership::roleOf($group, $member);

        return new self($member, canPost: $role !== null, canManage: $role?->canManage() ?? false, group: $group);
    }

    /** Kept out of `for()` so the write paths do not read a column only the talk page asks for. */
    public static function notifyLevel(Group $group, Member $member): ?TalkNotifyLevel
    {
        $level = DB::table('group_members')
            ->where('group_id', $group->getKey())
            ->where('member_id', $member->getKey())
            ->value('talk_notify_level');

        return TalkNotifyLevel::tryFrom((string) $level);
    }

    /** Written by this member — a withdrawn author (null) is nobody's. */
    public function owns(GroupMessage $message): bool
    {
        return $message->member_id !== null && $message->member_id === $this->member->getKey();
    }

    /**
     * Rewriting is speaking in the room, so an author who has left it may retract their words and not change them.
     * A picture sticker's body is the picture's name, which its sender never wrote.
     */
    public function canEdit(GroupMessage $message): bool
    {
        return $this->canPost && $this->owns($message) && $message->sticker_id === null;
    }

    /**
     * An author who has since left the group keeps the ability to retract their own words. The owner of an AI account
     * is not asked to be in the group themselves, where they have only the account take part.
     */
    public function canDelete(GroupMessage $message): bool
    {
        return $this->owns($message)
            || $this->canManage
            || ($this->member->isOwnerOf($message->author) && PostAccess::canViewBoard($this->group, $this->member));
    }
}
