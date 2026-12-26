<?php

namespace App\Features\Group\Actions;

use App\Features\Group\BoardSweep;
use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\GroupMembership;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\ImportedAuthor;
use App\Models\Member;
use Closure;
use Illuminate\Support\Facades\DB;

class DeleteGroup
{
    public function __invoke(Member $actor, Group $group): void
    {
        $this->sweep($group, function (Group $locked) use ($actor): bool {
            if (! GroupMembership::isAdmin($locked, $actor)) {
                throw new GroupActionException(GroupActionFailure::NotAdmin);
            }

            return true;
        });
    }

    /**
     * No authorization: the `purge()` half of the Action split (docs/internals/feature-modules.md, "Surface responsibilities").
     * Every File and reaction under the group is collected under the group row's lock and, for the
     * boards, under each topic's and event's, and the bytes are purged after the commit
     * (docs/internals/group-boards.md, "Tearing a group down").
     */
    public function purge(Group $group): void
    {
        $this->sweep($group);
    }

    /** `purge()` for a group its only member is leaving: one somebody has joined by now stays, and so does the leaver's seat. */
    public function purgeUnlessJoined(Group $group, Member $leaving): void
    {
        $this->sweep($group, fn (Group $locked): bool => ! $locked->members()->where('member_id', '!=', $leaving->getKey())->exists());
    }

    /** @param (Closure(Group): bool)|null $proceeds asked under the locks; false leaves the group as it is */
    private function sweep(Group $group, ?Closure $proceeds = null): void
    {
        $fileIds = DB::transaction(function () use ($group, $proceeds): array {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return []; // already deleted by a concurrent request
            }
            $groupId = (int) $locked->getKey();

            BoardSweep::holdBoards($groupId);

            // After holdBoards, because this read takes the snapshot (docs/internals/group-boards.md, "Tearing a group down").
            if ($proceeds !== null && ! $proceeds($locked)) {
                return [];
            }

            $topics = DB::table('group_topics')->where('group_id', $groupId)->select('id');
            $events = DB::table('group_events')->where('group_id', $groupId)->select('id');
            $topicComments = DB::table('group_topic_comments')->whereIn('group_topic_id', $topics)->select('id');
            $eventComments = DB::table('group_event_comments')->whereIn('group_event_id', $events)->select('id');

            $fileIds = DB::table('files')
                ->whereIn('id', DB::table('group_message_images')
                    ->join('group_messages', 'group_messages.id', '=', 'group_message_images.group_message_id')
                    ->where('group_messages.group_id', $groupId)
                    ->select('group_message_images.file_id'))
                ->orWhereIn('id', DB::table('group_topic_images')->whereIn('post_id', $topics)->select('file_id'))
                ->orWhereIn('id', DB::table('group_topic_comment_images')->whereIn('post_id', $topicComments)->select('file_id'))
                ->orWhereIn('id', DB::table('group_event_images')->whereIn('post_id', $events)->select('file_id'))
                ->orWhereIn('id', DB::table('group_event_comment_images')->whereIn('post_id', $eventComments)->select('file_id'))
                ->orWhereIn('id', DB::table('stickers')->where('group_id', $groupId)->whereNotNull('file_id')->select('file_id'))
                ->orWhereIn('id', DB::table('group_covers')->where('group_id', $groupId)->select('file_id'))
                ->pluck('id')
                ->all();

            BoardSweep::messages((new GroupMessage)->getMorphClass(), $groupId);
            BoardSweep::rows((new GroupTopic)->getMorphClass(), 'group_topics', $groupId);
            BoardSweep::rows((new GroupEvent)->getMorphClass(), 'group_events', $groupId);
            BoardSweep::comments((new GroupTopicComment)->getMorphClass(), 'group_topic_comments', 'group_topic_id', (clone $topics)->orderBy('id')->pluck('id'));
            BoardSweep::comments((new GroupEventComment)->getMorphClass(), 'group_event_comments', 'group_event_id', (clone $events)->orderBy('id')->pluck('id'));

            // `groups.file_id` is a mutable self-column: read under the lock, or an edit that just
            // replaced the image would orphan the new File.
            $image = $locked->file_id;
            $locked->delete();

            return $image === null ? $fileIds : [...$fileIds, (int) $image];
        }, attempts: 3);

        BoardSweep::files($fileIds);
        // Names of people who may never have joined the site go with the last of their words.
        ImportedAuthor::query()->whereDoesntHave('messages')->whereDoesntHave('topics')->whereDoesntHave('topicComments')->delete();
    }
}
