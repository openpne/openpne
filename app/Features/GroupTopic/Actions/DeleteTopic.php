<?php

namespace App\Features\GroupTopic\Actions;

use App\Features\Group\BoardSweep;
use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\GroupTalk\TalkWriteLock;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\GroupTopic\Exceptions\GroupTopicActionFailure;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Polls\PollSweep;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Reaction;
use Illuminate\Support\Facades\DB;

class DeleteTopic
{
    public function __invoke(Member $actor, GroupTopic $topic): void
    {
        if (! GroupTopicAccess::canDeleteTopic($topic, $actor)) {
            throw new GroupTopicActionException(GroupTopicActionFailure::CannotDelete);
        }

        $this->purge($topic);
    }

    /**
     * No authorization: the `purge()` half of the Action split (docs/internals/feature-modules.md, "Surface responsibilities").
     * The cascade drops the comments and the `*_image` link rows but never the File bytes nor the
     * reactions, the topic's own included, so both are collected under the topic lock; the reactions go
     * inside the transaction and the Files after it.
     */
    public function purge(GroupTopic $topic): void
    {
        $said = $topic->talkTo()->first();

        $fileIds = DB::transaction(function () use ($topic, $said): array {
            // Before the topic's own lock, as the deletion of a message goes on to the topics made of it.
            $named = $said !== null && TalkWriteLock::hold($said);
            $locked = GroupTopic::whereKey($topic->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return [];
            }

            Reaction::query()->where('reactable_type', $locked->getMorphClass())->where('reactable_id', $locked->getKey())->delete();
            PollSweep::of($locked->getMorphClass(), [(int) $locked->getKey()]);
            $comments = DB::table('group_topic_comments')->where('group_topic_id', $locked->getKey())->select('id');

            // The transaction's first consistent read, so its snapshot is taken under the lock above.
            $fileIds = DB::table('files')
                ->whereIn('id', DB::table('group_topic_images')->where('post_id', $locked->getKey())->select('file_id'))
                ->orWhereIn('id', DB::table('group_topic_comment_images')->whereIn('post_id', $comments)->select('file_id'))
                ->pluck('id')
                ->all();

            BoardSweep::comments((new GroupTopicComment)->getMorphClass(), 'group_topic_comments', 'group_topic_id', [(int) $locked->getKey()]);

            $locked->delete();
            if ($named) {
                TalkReactionVersion::bump($said);
            }

            return $fileIds;
        }, attempts: 3);

        BoardSweep::files($fileIds);
    }
}
