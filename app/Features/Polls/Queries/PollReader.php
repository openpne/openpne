<?php

declare(strict_types=1);

namespace App\Features\Polls\Queries;

use App\Features\Polls\PollHost;
use App\Models\Diary;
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
use App\Support\ViewerRelations;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * The polls a page draws, read together: every post that may have one announces itself as it is read, and
 * the first to be drawn asks for them all. Scoped to the request or job, never static.
 */
final class PollReader
{
    /** Well above a page: a timeline thread is drawn whole, however many replies it has. */
    private const MAX_PENDING = 20_000;

    /** @var array<string, Poll|null> by "type:id" of the post, null for one without a poll */
    private array $ofPost = [];

    /** @var array<string, array<int, true>> posts announced and not yet asked for, by type */
    private array $pending = [];

    /** @var array<int, Poll> */
    private array $polls = [];

    /** @var array<int, array<int, PollTally>> by viewer, 0 for a guest, and poll */
    private array $tallies = [];

    public function __construct(private readonly PollTallies $tally) {}

    public function note(Model $post): void
    {
        $id = (int) $post->getKey();

        // A post read without its key is never drawn.
        if ($id > 0 && ! array_key_exists($post->getMorphClass().':'.$id, $this->ofPost)) {
            // More than a page: a command walking a table, which draws none of them.
            if (count($this->pending[$post->getMorphClass()] ?? []) >= self::MAX_PENDING) {
                $this->pending[$post->getMorphClass()] = [];
            }
            $this->pending[$post->getMorphClass()][$id] = true;
        }
    }

    /**
     * Asks for the polls of a list about to be drawn that may be longer than MAX_PENDING, where the posts
     * would otherwise be asked about one by one.
     *
     * @param  iterable<Model>  $posts
     */
    public function readAll(iterable $posts, ?Member $viewer): void
    {
        foreach ($posts as $post) {
            if (! array_key_exists($post->getMorphClass().':'.$post->getKey(), $this->ofPost)) {
                $this->pending[$post->getMorphClass()][(int) $post->getKey()] = true;
            }
        }
        if ($this->pending !== [] && Feature::Polls->enabled()) {
            $this->read($viewer);
        }
    }

    public function of(Model $post, ?Member $viewer): ?Poll
    {
        if (! isset(PollHost::RELATIONS[$post::class]) || ! Feature::Polls->enabled()) {
            return null;
        }

        $key = $post->getMorphClass().':'.$post->getKey();

        if (! array_key_exists($key, $this->ofPost)) {
            $this->note($post);
            $this->read($viewer);
        }

        return $this->ofPost[$key];
    }

    /** @param  iterable<Poll>  $polls  drawn away from their posts, through a link */
    public function add(iterable $polls): void
    {
        foreach ($polls as $poll) {
            $this->polls[(int) $poll->getKey()] ??= $poll;
        }
    }

    public function tally(Poll $poll, ?Member $viewer): PollTally
    {
        $reader = (int) $viewer?->getKey();
        $id = (int) $poll->getKey();

        if (! isset($this->tallies[$reader][$id])) {
            $this->polls[$id] ??= $poll;
            $new = array_values(array_diff_key($this->polls, $this->tallies[$reader] ?? []));
            $this->tallies[$reader] = ($this->tallies[$reader] ?? []) + ($this->tally)($new, $viewer);
        }

        return $this->tallies[$reader][$id];
    }

    /**
     * What a poll is read with: its choices, and what {@see PollHost} reads of its post.
     *
     * @return array<int|string, string|\Closure>
     */
    public static function withPosts(): array
    {
        return ['options', 'pollable' => static fn (MorphTo $post) => $post->morphWith(PollHost::RELATIONS)];
    }

    private function read(?Member $viewer): void
    {
        $asked = $this->pending;
        $this->pending = [];

        $query = Poll::query()->with(self::withPosts());
        foreach ($asked as $type => $ids) {
            $query->orWhere(fn ($where) => $where->where('pollable_type', $type)->whereIntegerInRaw('pollable_id', array_keys($ids)));
            foreach ($ids as $id => $true) {
                $this->ofPost[$type.':'.$id] = null;
            }
        }

        $polls = $query->get();
        self::warm($polls, $viewer);
        $this->add($polls);
        foreach ($polls as $poll) {
            $this->ofPost[$poll->pollable_type.':'.$poll->pollable_id] = $poll;
        }
    }

    /**
     * What {@see PollHost} asks of the reader, for every post at once. A poll drawn through a link may be
     * from anyone, and even on its own page a row's owner is asked about by itself otherwise.
     *
     * @param  Collection<int, Poll>  $polls
     */
    public static function warm(Collection $polls, ?Member $viewer): void
    {
        if ($viewer === null) {
            return;
        }

        $groups = $polls->map(static fn (Poll $poll): mixed => match (true) {
            $poll->pollable instanceof GroupMessage, $poll->pollable instanceof GroupTopic, $poll->pollable instanceof GroupEvent => $poll->pollable->group_id,
            $poll->pollable instanceof GroupTopicComment => $poll->pollable->topic->group_id,
            $poll->pollable instanceof GroupEventComment => $poll->pollable->event->group_id,
            default => null,
        })->filter()->unique()->values()->all();
        // The owner each rule asks about: a diary's for its comments, the root's for a reply.
        $owners = $polls->map(static fn (Poll $poll): mixed => match (true) {
            $poll->pollable instanceof Diary => $poll->pollable->member_id,
            $poll->pollable instanceof DiaryComment => $poll->pollable->diary->member_id,
            $poll->pollable instanceof TimelinePost => $poll->pollable->parent->member_id ?? $poll->pollable->member_id,
            default => null,
        })->filter()->unique()->values()->all();

        $relations = app(ViewerRelations::class);
        if ($groups !== []) {
            $relations->warmRoles($viewer, $groups);
        }
        if ($owners !== []) {
            $relations->warmBlocks($viewer, $owners);
            $relations->warmFriends($viewer, $owners);
        }
    }
}
