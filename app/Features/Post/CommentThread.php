<?php

declare(strict_types=1);

namespace App\Features\Post;

use App\Models\Post;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * OpenPNE 3's comment list pager: a page is fetched in either order and always listed oldest first (docs/internals/diary.md,
 * "The thread pages by number"; docs/internals/group-boards.md, "Comment threads page by id"). A diary's goes by `number`,
 * a tie broken by `id` so a migrated duplicate has the same page edge on every engine, and its size can be switched.
 */
final class CommentThread
{
    /** The size a thread opens with. */
    public const SIZE = 20;

    public const SIZES = [self::SIZE, 100];

    /** @param  Collection<int, covariant Post>  $comments  the current page, oldest first */
    private function __construct(
        public readonly Post $post,
        public readonly Collection $comments,
        public readonly int $total,
        public readonly int $size,
        public readonly bool $ascending,
        public readonly int $page,
        public readonly int $lastPage,
    ) {}

    public static function paginate(Post $post, mixed $order = null, mixed $page = null, mixed $size = null): self
    {
        $size = self::sizes($post::KIND) && in_array((int) $size, self::SIZES, true) ? (int) $size : self::SIZE;
        $ascending = is_string($order) && strtolower($order) === 'asc';

        $total = $post->comments()->count();
        $lastPage = max(1, (int) ceil($total / $size));
        $page = max(1, min((int) ($page ?: 1), $lastPage));

        $comments = $post->comments()->with(['member.avatar.file', 'images.file', 'linkCard.image', 'pictureSticker.file']);
        foreach (self::order($post::KIND) as $column) {
            $comments->orderBy($column, $ascending ? 'asc' : 'desc');
        }
        $comments = $comments->forPage($page, $size)->get();

        if (! $ascending) {
            $comments = $comments->reverse()->values();
        }
        $comments->each->setRelation($post::KIND->comments()->up(), $post);

        return new self($post, $comments, $total, $size, $ascending, $page, $lastPage);
    }

    /**
     * The page, in the order and size a thread opens with, that a comment is on; none for the first.
     *
     * @return array{page?: int}
     */
    public static function pageOf(Post $comment): array
    {
        $newer = $comment->newQuery()->where($comment::KIND->parentColumn(), $comment->under())
            ->where(fn (Builder $newer) => self::order($comment::KIND->parent()) === ['id']
                ? $newer->where('id', '>', $comment->getKey())
                : $newer->where('number', '>', $comment->number)
                    ->orWhere(fn (Builder $tied) => $tied->where('number', $comment->number)->where('id', '>', $comment->getKey())))
            ->count();

        return $newer < self::SIZE ? [] : ['page' => intdiv($newer, self::SIZE) + 1];
    }

    /** Where a comment is read, at the comment itself. */
    public static function addressOf(Post $comment, bool $absolute = false): string
    {
        return self::pageUrl($comment, $absolute)."#comment-{$comment->getKey()}";
    }

    public static function pageUrl(Post $comment, bool $absolute = true): string
    {
        [$route, $parameter] = $comment::KIND->page();

        return route($route, [$parameter => $comment->under(), ...self::pageOf($comment)], $absolute);
    }

    /** @return list<string> */
    private static function order(PostKind $kind): array
    {
        return $kind === PostKind::Diary ? ['number', 'id'] : ['id'];
    }

    private static function sizes(PostKind $kind): bool
    {
        return $kind === PostKind::Diary;
    }

    public function hasPages(): bool
    {
        return $this->lastPage > 1;
    }

    /** OpenPNE 3 offers the size switch once the smallest size would split the thread. */
    public function offersSizeSwitch(): bool
    {
        return self::sizes($this->post::KIND) && $this->total > self::SIZE;
    }

    /** @return list<int> */
    public function otherSizes(): array
    {
        return array_values(array_diff(self::SIZES, [$this->size]));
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

    /** What every serializer of a thread says besides the comments. */
    public function toPage(): array
    {
        return [
            'total' => $this->total,
            ...(self::sizes($this->post::KIND) ? ['size' => $this->size] : []),
            'page' => $this->page,
            'lastPage' => $this->lastPage,
            'ascending' => $this->ascending,
            'hasOlder' => $this->hasOlder(),
            'hasNewer' => $this->hasNewer(),
            'olderPage' => $this->hasOlder() ? $this->olderPage() : null,
            'newerPage' => $this->hasNewer() ? $this->newerPage() : null,
        ];
    }

    /** A show-page URL carrying this view state; order is dropped when default (newest first), page when 1. */
    public function link(int $page, bool $ascending, ?int $size = null): string
    {
        [$route, $parameter] = $this->post::KIND->page();

        return route($route, [
            $parameter => $this->post,
            ...(self::sizes($this->post::KIND) ? ['size' => $size ?? $this->size] : []),
            ...($ascending ? ['order' => 'asc'] : []),
            ...($page > 1 ? ['page' => $page] : []),
        ]);
    }
}
