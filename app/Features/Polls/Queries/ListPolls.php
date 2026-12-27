<?php

declare(strict_types=1);

namespace App\Features\Polls\Queries;

use App\Features\Diary\DiaryVisibilityScope;
use App\Features\Polls\PollHost;
use App\Features\Polls\PollListStatus;
use App\Features\Timeline\TimelineFeedScope;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The polls of the places a member takes part in, in every kind of post at once, the newest first
 * (docs/internals/polls.md, "A list of them"). What it lists {@see PollHost::canView()} lets the member read.
 */
class ListPolls
{
    public const PER_PAGE = 20;

    private const IN_A_GROUP = [GroupMessage::class, GroupTopic::class, GroupTopicComment::class, GroupEvent::class, GroupEventComment::class];

    private const OUTSIDE = [Diary::class, DiaryComment::class, TimelinePost::class];

    /**
     * @param  Group|null  $group  one the viewer may read, whose polls alone are listed; null for every group they are in, the diaries and the timeline
     * @param  int|null  $before  a poll's id: polls are made here and never migrated, so the id is the order they were asked in
     * @return array{Collection<int, Poll>, bool} the page, and whether there is more
     */
    public function __invoke(Member $viewer, PollListStatus $status = PollListStatus::Open, ?Group $group = null, bool $mine = false, bool $unanswered = false, ?int $before = null): array
    {
        $groups = $group !== null
            ? [(int) $group->getKey()]
            : DB::table('group_members')->where('member_id', $viewer->getKey())->pluck('group_id')->all();

        $query = Poll::query()->with(PollReader::withPosts());
        $this->during($query, $status);
        $this->askedIn($query, $group === null ? [...self::IN_A_GROUP, ...self::OUTSIDE] : self::IN_A_GROUP, $viewer, $groups, $mine ?: null);

        if ($unanswered) {
            $this->withoutVoteOf($query, $viewer);
        }
        if ($before !== null) {
            $query->where('polls.id', '<', $before);
        }

        $polls = $query->orderByDesc('polls.id')->limit(self::PER_PAGE + 1)->get();

        return [$polls->take(self::PER_PAGE), $polls->count() > self::PER_PAGE];
    }

    /**
     * The polls of the viewer's groups that wait for their vote by a set time, the first to end first: not their
     * own, not one they have put away, and not one without a deadline, which would wait for good on whoever leaves it.
     *
     * @return array{Collection<int, Poll>, int} the first of them, and how many more there are
     */
    public function awaiting(Member $viewer, int $limit): array
    {
        $groups = DB::table('group_members')->where('member_id', $viewer->getKey())->pluck('group_id')->all();
        if ($groups === []) {
            return [new Collection, 0];
        }

        $query = Poll::query()->whereNotNull('closes_at');
        $this->during($query, PollListStatus::Open);
        $this->askedIn($query, self::IN_A_GROUP, $viewer, $groups, mine: false);
        $this->withoutVoteOf($query, $viewer);
        $query->whereNotExists(fn ($passes) => $passes->from('poll_passes')
            ->whereColumn('poll_passes.poll_id', 'polls.id')->where('poll_passes.member_id', $viewer->getKey()));

        $polls = $query->clone()->with(PollReader::withPosts())->orderBy('closes_at')->orderBy('polls.id')->limit($limit + 1)->get();
        $more = $polls->count() > $limit ? $query->count() - $limit : 0;

        // A post may have been deleted since its poll was read.
        return [$polls->take($limit)->filter(static fn (Poll $poll): bool => PollHost::canVote($poll, $viewer))->values(), max(0, $more)];
    }

    /** @param  Builder<Poll>  $query */
    private function withoutVoteOf(Builder $query, Member $viewer): void
    {
        $query->whereNotExists(fn ($votes) => $votes->from('poll_votes')
            ->whereColumn('poll_votes.poll_id', 'polls.id')->where('poll_votes.member_id', $viewer->getKey()));
    }

    /**
     * The query counterpart of {@see Poll::hasEnded()}.
     *
     * @param  Builder<Poll>  $query
     */
    private function during(Builder $query, PollListStatus $status): void
    {
        $now = now();

        match ($status) {
            PollListStatus::All => null,
            PollListStatus::Open => $query->whereNull('closed_at')->where(fn (Builder $q) => $q->whereNull('closes_at')->orWhere('closes_at', '>', $now)),
            PollListStatus::Ended => $query->where(fn (Builder $q) => $q->whereNotNull('closed_at')->orWhere('closes_at', '<=', $now)),
        };
    }

    /**
     * @param  Builder<Poll>  $query
     * @param  list<class-string<Model>>  $kinds
     * @param  list<int>  $groups
     * @param  bool|null  $mine  true for the viewer's own alone, false for everybody else's, null for both
     */
    private function askedIn(Builder $query, array $kinds, Member $viewer, array $groups, ?bool $mine): void
    {
        $query->where(function (Builder $any) use ($kinds, $viewer, $groups, $mine): void {
            // With every kind switched off nothing would narrow the list.
            $any->whereRaw('1 = 0');

            foreach ($kinds as $kind) {
                $post = new $kind;
                if (! CardContext::forRecord($post)->feature()->enabled()) {
                    continue;
                }

                [$readable, $asked] = $this->readable($kind, $viewer, $groups);
                $readable->whereColumn("{$asked}.id", 'polls.pollable_id');
                if ($mine === true) {
                    $readable->where("{$asked}.member_id", $viewer->getKey());
                } elseif ($mine === false) {
                    // One whose author left has none.
                    $readable->where(fn (Builder $by) => $by->whereNull("{$asked}.member_id")->orWhere("{$asked}.member_id", '!=', $viewer->getKey()));
                }

                $any->orWhere(fn (Builder $q) => $q->where('polls.pollable_type', $post->getMorphClass())->whereExists($readable));
            }
        });
    }

    /**
     * The posts the viewer reads, and the name the row that carries the poll goes by among them: a comment is read by whoever
     * reads the post it is under, so that is the one the scope is put to.
     *
     * @param  class-string<Model>  $kind
     * @param  list<int>  $groups
     * @return array{Builder<covariant Model>, string}
     */
    private function readable(string $kind, Member $viewer, array $groups): array
    {
        [$posts, $asked] = match ($kind) {
            GroupTopicComment::class => [GroupTopic::query()->join('group_topic_comments', 'group_topic_comments.group_topic_id', '=', 'group_topics.id'), 'group_topic_comments'],
            GroupEventComment::class => [GroupEvent::query()->join('group_event_comments', 'group_event_comments.group_event_id', '=', 'group_events.id'), 'group_event_comments'],
            DiaryComment::class => [Diary::query()->join('diary_comments', 'diary_comments.diary_id', '=', 'diaries.id'), 'diary_comments'],
            // A post is the root of its own thread.
            TimelinePost::class => [TimelinePost::query()->join('timeline_posts as asked', 'timeline_posts.id', '=', DB::raw('COALESCE(asked.in_reply_to_id, asked.id)')), 'asked'],
            default => [$kind::query(), (new $kind)->getTable()],
        };

        match ($kind) {
            Diary::class, DiaryComment::class => DiaryVisibilityScope::applyReadable($posts, $viewer),
            TimelinePost::class => TimelineFeedScope::applyReadable($posts, $viewer),
            default => $posts->whereIntegerInRaw($posts->qualifyColumn('group_id'), $groups),
        };

        return [$posts, $asked];
    }
}
