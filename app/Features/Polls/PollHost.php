<?php

declare(strict_types=1);

namespace App\Features\Polls;

use App\Features\Diary\DiaryCommentThread;
use App\Features\Diary\DiaryReactionSurface;
use App\Features\Diary\DiaryTitle;
use App\Features\Group\BoardReactionSurface;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\GroupEventCommentThread;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTalk\TalkReactionSurface;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\GroupTopic\GroupTopicCommentThread;
use App\Features\Reactions\ReactionSurface;
use App\Features\Timeline\ReplyWindow;
use App\Features\Timeline\TimelineReactionSurface;
use App\LinkCard\CardContext;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Model;

/**
 * What a poll takes from the post it was made in: who sees it is who may read that post, and who votes
 * is who may react there, wherever its link is pasted (docs/internals/polls.md, "Whose poll it is").
 */
final class PollHost
{
    /**
     * What the rules below and the address read of each kind.
     *
     * @var array<class-string<Model>, list<string>>
     */
    public const RELATIONS = [
        GroupMessage::class => ['group', 'author'],
        GroupTopic::class => ['group', 'member'],
        GroupEvent::class => ['group', 'member'],
        GroupTopicComment::class => ['topic.group', 'member'],
        GroupEventComment::class => ['event.group', 'member'],
        TimelinePost::class => ['member', 'parent.member'],
        Diary::class => ['member'],
        DiaryComment::class => ['diary.member', 'member'],
    ];

    public static function canView(Poll $poll, ?Member $viewer): bool
    {
        $host = $poll->pollable;
        $kind = $host === null ? null : CardContext::forRecord($host);

        return $kind !== null && Feature::Polls->enabled() && $kind->feature()->enabled() && $kind->canView($host, $viewer);
    }

    public static function canVote(Poll $poll, ?Member $viewer): bool
    {
        return $viewer !== null && self::canView($poll, $viewer) && self::canVoteWhereSeen($poll, $viewer);
    }

    /** For a poll already known to be the viewer's to see, such as a row of a list that holds no other. */
    public static function canVoteWhereSeen(Poll $poll, Member $viewer): bool
    {
        $host = $poll->pollable;

        return match ($host::class) {
            GroupMessage::class => GroupTalkAccess::canPost($host->group, $viewer),
            GroupTopic::class => GroupTopicAccess::canComment($host, $viewer),
            GroupTopicComment::class => GroupTopicAccess::canComment($host->topic, $viewer),
            GroupEvent::class => GroupEventAccess::canComment($host, $viewer),
            GroupEventComment::class => GroupEventAccess::canComment($host->event, $viewer),
            default => true,
        };
    }

    /** Its author's alone, or the owner's of the AI account that made it, which has no screen; someone who moderates the place deletes the post. */
    public static function canManage(Poll $poll, ?Member $viewer): bool
    {
        if ($viewer === null || $poll->pollable === null) {
            return false;
        }

        return $poll->pollable->member_id === $viewer->getKey()
            ? self::canVote($poll, $viewer)
            // Not asked to be in the group themselves, where they have only the account take part.
            : $viewer->isOwnerOf(self::author($poll)) && self::canView($poll, $viewer);
    }

    public static function author(Poll $poll): ?Member
    {
        return $poll->pollable instanceof GroupMessage ? $poll->pollable->author : $poll->pollable?->member;
    }

    /** The locks and the talk's version, which a vote needs exactly as a reaction on the post does. */
    public static function surface(Model $host): ReactionSurface
    {
        return match ($host::class) {
            GroupMessage::class => new TalkReactionSurface,
            TimelinePost::class => new TimelineReactionSurface,
            Diary::class, DiaryComment::class => new DiaryReactionSurface,
            default => new BoardReactionSurface,
        };
    }

    /** The name of the place, for a poll drawn away from it. */
    public static function place(Model $host): string
    {
        return match ($host::class) {
            GroupMessage::class => (string) $host->group->name,
            GroupTopic::class, GroupEvent::class => (string) $host->name,
            GroupTopicComment::class => (string) $host->topic->name,
            GroupEventComment::class => (string) $host->event->name,
            Diary::class => DiaryTitle::label($host),
            DiaryComment::class => DiaryTitle::label($host->diary),
            default => __('%Activity%'),
        };
    }

    /** The group a post of a group is in; null for a diary, the timeline and their comments. */
    public static function group(Model $host): ?Group
    {
        return match ($host::class) {
            GroupMessage::class, GroupTopic::class, GroupEvent::class => $host->group,
            GroupTopicComment::class => $host->topic->group,
            GroupEventComment::class => $host->event->group,
            default => null,
        };
    }

    /** The page the poll is read on, at the poll itself: a comment has no address of its own. */
    public static function url(Poll $poll): string
    {
        $host = $poll->pollable;
        $url = match ($host::class) {
            // The talk goes to the message by itself.
            GroupMessage::class => route('group.talk.show', ['group' => $host->group_id, 'm' => $host->getKey()]),
            GroupTopic::class => route('group.topics.show', $host->getKey()),
            GroupEvent::class => route('group.events.show', $host->getKey()),
            GroupTopicComment::class => route('group.topics.show', ['topic' => $host->group_topic_id, ...GroupTopicCommentThread::pageOf($host)]),
            GroupEventComment::class => route('group.events.show', ['event' => $host->group_event_id, ...GroupEventCommentThread::pageOf($host)]),
            Diary::class => route('diary.show', $host->getKey()),
            DiaryComment::class => route('diary.show', ['diary' => $host->diary_id, ...DiaryCommentThread::pageOf($host)]),
            default => ReplyWindow::page($host),
        };

        return $host instanceof GroupMessage ? $url : $url.'#poll-'.$poll->getKey();
    }
}
