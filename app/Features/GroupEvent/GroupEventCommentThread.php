<?php

namespace App\Features\GroupEvent;

use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use Illuminate\Support\Collection;

/** See docs/internals/group-boards.md, "Comment threads page by id". */
final class GroupEventCommentThread
{
    /** Fixed page size (OpenPNE 3 communityEventComment list component). */
    public const SIZE = 20;

    /** @param  Collection<int, GroupEventComment>  $comments  the current page, ascending by id */
    private function __construct(
        public readonly GroupEvent $event,
        public readonly Collection $comments,
        public readonly int $total,
        public readonly bool $ascending,
        public readonly int $page,
        public readonly int $lastPage,
    ) {}

    public static function paginate(GroupEvent $event, mixed $order = null, mixed $page = null): self
    {
        $ascending = is_string($order) && strtolower($order) === 'asc';

        $total = $event->comments()->count();
        $lastPage = max(1, (int) ceil($total / self::SIZE));
        $page = max(1, min((int) ($page ?: 1), $lastPage));

        $comments = $event->comments()->with(['member.avatar.file', 'images.file', 'linkCard.image', 'pictureSticker.file'])
            ->orderBy('id', $ascending ? 'asc' : 'desc')
            ->forPage($page, self::SIZE)
            ->get();

        if (! $ascending) {
            $comments = $comments->reverse()->values();
        }
        $comments->each->setRelation('event', $event);

        return new self($event, $comments, $total, $ascending, $page, $lastPage);
    }

    /**
     * The page, in the order a thread opens with, that a comment is on; none for the first.
     *
     * @return array{page?: int}
     */
    public static function pageOf(GroupEventComment $comment): array
    {
        $newer = GroupEventComment::where('group_event_id', $comment->group_event_id)->where('id', '>', $comment->getKey())->count();

        return $newer < self::SIZE ? [] : ['page' => intdiv($newer, self::SIZE) + 1];
    }

    /** Where a comment is read, at the comment itself. */
    public static function addressOf(GroupEventComment $comment): string
    {
        return route('group.events.show', ['event' => $comment->group_event_id, ...self::pageOf($comment)], absolute: false)."#comment-{$comment->getKey()}";
    }

    public function hasPages(): bool
    {
        return $this->lastPage > 1;
    }

    public function hasOlder(): bool
    {
        return $this->ascending ? $this->page > 1 : $this->page < $this->lastPage;
    }

    public function hasNewer(): bool
    {
        return $this->ascending ? $this->page < $this->lastPage : $this->page > 1;
    }

    public function olderPage(): int
    {
        return $this->ascending ? $this->page - 1 : $this->page + 1;
    }

    public function newerPage(): int
    {
        return $this->ascending ? $this->page + 1 : $this->page - 1;
    }

    public function firstNumber(): ?int
    {
        return $this->comments->first()?->number;
    }

    public function lastNumber(): ?int
    {
        return $this->comments->last()?->number;
    }

    /** A show-page URL carrying this view state; order is dropped when default (DESC), page when 1. */
    public function link(int $page, bool $ascending): string
    {
        $params = ['event' => $this->event];
        if ($ascending) {
            $params['order'] = 'asc';
        }
        if ($page > 1) {
            $params['page'] = $page;
        }

        return route('group.events.show', $params);
    }
}
