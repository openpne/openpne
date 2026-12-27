<?php

declare(strict_types=1);

namespace App\Features\Timeline;

use App\Models\TimelinePost;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * The part of a thread one answer draws, oldest first (docs/internals/timeline.md, "A window of the
 * replies"). A position is a reply's id and need not be a live reply's, so a link outlives the one it names.
 */
final readonly class ReplyWindow
{
    /** With the root, no more posts than ConsumeNotificationRows looks for in SQL. */
    public const SIZE = 40;

    /** How many stand above the reply that was asked for. */
    private const LEAD = 10;

    public const PARAM = 'replies';

    /** Names the reply a reader is sent to. */
    public const REPLY = 'reply';

    /**
     * @param  Collection<int, TimelinePost>  $rows  oldest first
     * @param  string|null  $earlier  the {@see PARAM} of the window before this one, null at the thread's start
     * @param  string|null  $later  that of the window after it, null at the thread's end
     * @param  string|null  $at  its own, null where a reader comes in
     */
    private function __construct(
        public Collection $rows,
        public ?string $earlier,
        public ?string $later,
        public ?string $at = null,
    ) {}

    /** A malformed position reads as none: the newest replies. */
    public static function fromRequest(TimelinePost $root, Request $request): self
    {
        $at = $request->query(self::PARAM);
        if (is_string($at) && preg_match('/\A(before|after)-(\d{1,18})\z/', $at, $matches) === 1) {
            return $matches[1] === 'before' ? self::before($root, (int) $matches[2]) : self::after($root, (int) $matches[2]);
        }

        $reply = self::requested($request);

        return $reply === null ? self::newest($root) : self::around($root, $reply);
    }

    /** The reply the address names, or null. */
    public static function requested(Request $request): ?int
    {
        $reply = $request->query(self::REPLY);

        return is_string($reply) && preg_match('/\A\d{1,18}\z/', $reply) === 1 ? (int) $reply : null;
    }

    public static function newest(TimelinePost $root): self
    {
        [$ids, $more] = self::ids((int) $root->getKey(), '<', PHP_INT_MAX, self::SIZE);

        return self::of($ids, $more ? "before-{$ids[0]}" : null, null);
    }

    public static function before(TimelinePost $root, int $id): self
    {
        [$ids, $more] = self::ids((int) $root->getKey(), '<', $id, self::SIZE);
        // Every earlier reply may have been deleted meanwhile; the way on stays.
        $last = $ids === [] ? max(0, $id - 1) : end($ids);

        return self::of($ids, $more ? "before-{$ids[0]}" : null, self::ids((int) $root->getKey(), '>', $last, 0)[1] ? "after-{$last}" : null, "before-{$id}");
    }

    public static function after(TimelinePost $root, int $id): self
    {
        [$ids, $more] = self::ids((int) $root->getKey(), '>', $id, self::SIZE);
        $first = $ids[0] ?? $id + 1;

        return self::of($ids, self::ids((int) $root->getKey(), '<', $first, 0)[1] ? "before-{$first}" : null, $more ? 'after-'.end($ids) : null, "after-{$id}");
    }

    /** Near the end of the thread this is the newest window, so a thread that fits one is drawn whole. */
    private static function around(TimelinePost $root, int $id): self
    {
        [$from, $later] = self::ids((int) $root->getKey(), '>', $id - 1, self::SIZE - self::LEAD);
        if (! $later) {
            return self::newest($root);
        }

        [$lead, $earlier] = self::ids((int) $root->getKey(), '<', $id, self::LEAD);

        return self::of([...$lead, ...$from], $earlier ? "before-{$lead[0]}" : null, 'after-'.end($from));
    }

    /** The thread page that draws this post, whether it is the root or a reply however old. */
    public static function page(TimelinePost $post, bool $absolute = true): string
    {
        return $post->in_reply_to_id === null
            ? route('timeline.show', ['timelinePost' => $post->getKey()], $absolute)
            : route('timeline.show', ['timelinePost' => $post->in_reply_to_id, self::REPLY => $post->getKey()], $absolute);
    }

    /** That page, opened at the post. */
    public static function address(TimelinePost $post, bool $absolute = true): string
    {
        return self::page($post, $absolute).($post->in_reply_to_id === null ? '' : '#timeline-'.$post->getKey());
    }

    /**
     * Where a deleted reply stood: the thread's plain address while that shows the place, and
     * otherwise the reply after it.
     */
    public static function addressAfterDeleting(int $rootId, int $replyId): string
    {
        [$later, $more] = self::ids($rootId, '>', $replyId, self::SIZE - 1);
        if (! $more) {
            return route('timeline.show', ['timelinePost' => $rootId]);
        }

        return self::address((new TimelinePost)->forceFill(['id' => $later[0], 'in_reply_to_id' => $rootId]));
    }

    /** @param  list<int>  $ids */
    private static function of(array $ids, ?string $earlier, ?string $later, ?string $at = null): self
    {
        return new self(TimelinePost::query()->whereKey($ids)->orderBy('id')->get(), $earlier, $later, $at);
    }

    /**
     * The $size replies nearest to a place on one side of it, oldest first, and whether more lie beyond
     * them. Ids alone, from the thread's own index: asked for whole rows in id order, MySQL may walk the
     * table from its end until it has met enough of the thread's.
     *
     * @param  '<'|'>'  $side
     * @return array{list<int>, bool}
     */
    private static function ids(int $rootId, string $side, int $id, int $size): array
    {
        $ids = TimelinePost::query()->toBase()->forceIndex(TimelinePost::TIME_AXIS_INDEX)
            ->where('in_reply_to_id', $rootId)
            ->where('id', $side, $id)
            ->orderBy('id', $side === '<' ? 'desc' : 'asc')
            ->limit($size + 1)
            ->pluck('id')->map(intval(...))->all();
        $kept = array_slice($ids, 0, $size);

        return [$side === '<' ? array_reverse($kept) : $kept, count($ids) > $size];
    }
}
