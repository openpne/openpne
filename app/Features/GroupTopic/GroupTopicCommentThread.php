<?php

namespace App\Features\GroupTopic;

use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use Illuminate\Support\Collection;

/** See docs/internals/group-boards.md, "Comment threads page by id". */
final class GroupTopicCommentThread
{
    /** Fixed page size (OpenPNE 3 communityTopicComment list component). */
    public const SIZE = 20;

    /** @param  Collection<int, GroupTopicComment>  $comments  the current page, ascending by id */
    private function __construct(
        public readonly GroupTopic $topic,
        public readonly Collection $comments,
        public readonly int $total,
        public readonly bool $ascending,
        public readonly int $page,
        public readonly int $lastPage,
    ) {}

    public static function paginate(GroupTopic $topic, mixed $order = null, mixed $page = null): self
    {
        $ascending = is_string($order) && strtolower($order) === 'asc';

        $total = $topic->comments()->count();
        $lastPage = max(1, (int) ceil($total / self::SIZE));
        $page = max(1, min((int) ($page ?: 1), $lastPage));

        $comments = $topic->comments()->with(['member.avatar.file', 'importedAuthor', 'images.file', 'linkCard.image', 'pictureSticker.file'])
            ->orderBy('id', $ascending ? 'asc' : 'desc')
            ->forPage($page, self::SIZE)
            ->get();

        if (! $ascending) {
            $comments = $comments->reverse()->values();
        }
        $comments->each->setRelation('topic', $topic);

        return new self($topic, $comments, $total, $ascending, $page, $lastPage);
    }

    /**
     * The page, in the order a thread opens with, that a comment is on; none for the first.
     *
     * @return array{page?: int}
     */
    public static function pageOf(GroupTopicComment $comment): array
    {
        $newer = GroupTopicComment::where('group_topic_id', $comment->group_topic_id)->where('id', '>', $comment->getKey())->count();

        return $newer < self::SIZE ? [] : ['page' => intdiv($newer, self::SIZE) + 1];
    }

    /** Where a comment is read, at the comment itself. */
    public static function addressOf(GroupTopicComment $comment): string
    {
        return route('group.topics.show', ['topic' => $comment->group_topic_id, ...self::pageOf($comment)], absolute: false)."#comment-{$comment->getKey()}";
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
        $params = ['topic' => $this->topic];
        if ($ascending) {
            $params['order'] = 'asc';
        }
        if ($page > 1) {
            $params['page'] = $page;
        }

        return route('group.topics.show', $params);
    }
}
