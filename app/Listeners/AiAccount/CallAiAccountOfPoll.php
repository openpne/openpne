<?php

declare(strict_types=1);

namespace App\Listeners\AiAccount;

use App\Features\AiAccount\Calls\CallAct;
use App\Features\AiAccount\Calls\CallPlace;
use App\Features\AiAccount\Calls\RecordCall;
use App\Features\Block\BlockLookup;
use App\Features\Polls\Events\PollVoted;
use App\Features\Polls\PollHost;
use App\Features\Polls\Queries\PollReader;
use App\Models\DiaryComment;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Support\Feature;
use Throwable;

/** A vote in a poll an AI account made calls it: it asked, and this is the answer (docs/internals/ai-calls.md, "A vote in its poll"). */
final class CallAiAccountOfPoll
{
    public function __construct(private readonly RecordCall $record) {}

    /** The vote stands whatever becomes of this. */
    public function handle(PollVoted $event): void
    {
        try {
            $this->call($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function call(PollVoted $event): void
    {
        if (! Feature::Mcp->enabled()) {
            return;
        }

        $poll = Poll::query()->with(PollReader::withPosts())->find($event->pollId);
        $aiAccount = $poll?->pollable === null ? null : PollHost::author($poll);
        $voter = Member::find($event->voterId);
        if ($aiAccount === null || $voter === null || ! $aiAccount->isAiAccount() || $aiAccount->is_login_rejected
            || $aiAccount->is($voter) || ! PollHost::canVote($poll, $aiAccount) || BlockLookup::hasAnyBlockBetween($aiAccount, $voter)) {
            return;
        }

        $host = $poll->pollable;
        [$place, $id, $group, $comment] = match ($host::class) {
            GroupMessage::class => [CallPlace::TalkMessage, $host->getKey(), $host->group_id, null],
            GroupTopic::class => [CallPlace::Topic, $host->getKey(), $host->group_id, null],
            GroupTopicComment::class => [CallPlace::Topic, $host->group_topic_id, $host->topic->group_id, $host->getKey()],
            GroupEvent::class => [CallPlace::Event, $host->getKey(), $host->group_id, null],
            GroupEventComment::class => [CallPlace::Event, $host->group_event_id, $host->event->group_id, $host->getKey()],
            TimelinePost::class => [CallPlace::TimelinePost, $host->getKey(), null, null],
            DiaryComment::class => [CallPlace::Diary, $host->diary_id, null, $host->getKey()],
            default => [CallPlace::Diary, $host->getKey(), null, null],
        };

        // Nobody learns who voted where names are off, its author included (docs/internals/polls.md, "Names").
        ($this->record)($aiAccount, $voter, $place, (int) $id, $group === null ? null : (int) $group, $comment === null ? null : (int) $comment,
            CallAct::Voted, (int) $poll->getKey(), namesCaller: $poll->shows_names);
    }
}
