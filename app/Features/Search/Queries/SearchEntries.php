<?php

declare(strict_types=1);

namespace App\Features\Search\Queries;

use App\Features\Diary\DiarySearch;
use App\Features\Diary\DiaryVisibilityScope;
use App\Features\Diary\Queries\SearchDiaries;
use App\Features\DirectMessage\Queries\SearchDirectMessages;
use App\Features\Group\BoardReadScope;
use App\Features\GroupCalendar\Queries\SearchCalendarEntries;
use App\Features\Search\Data\SearchPage;
use App\Features\Search\Ranked\RankedWindow;
use App\Features\Search\Ranked\SearchWords;
use App\Features\Search\SearchKind;
use App\Features\Timeline\TimelineFeedScope;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Database\SearchCollation;
use App\Support\Stream\StreamCursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** One page of one kind, out of the rows its own site-wide list would show the reader (docs/internals/search.md). */
class SearchEntries
{
    public const PER_PAGE = 20;

    public function __construct(private readonly SearchDirectMessages $messages, private readonly SearchCalendarEntries $calendar) {}

    /**
     * @param  non-empty-list<string>  $terms  as SearchDiaries::terms() splits them; all must match
     * @return SearchPage<Model>
     */
    public function __invoke(Member $viewer, SearchKind $kind, array $terms, ?StreamCursor $before = null, ?int $window = null, int $perPage = self::PER_PAGE): SearchPage
    {
        $window ??= $kind->window();
        if ($kind === SearchKind::Message) {
            return ($this->messages)($viewer, $terms, $before, $window, $perPage);
        }

        if ($kind === SearchKind::Calendar) {
            return ($this->calendar)($viewer, $terms, $before, $window, $perPage);
        }

        [$rows, $index] = $this->axis($kind, $viewer);

        $level = (int) config('openpne.search_level');
        if ($level > 0 && $kind !== SearchKind::Group) {
            return SearchWindow::hydrate($this->ranked($rows, $index, $viewer, $kind, SearchWords::units($terms, $level), $before, $window), $this->rows($kind));
        }

        $page = SearchWindow::read($rows, $index, self::timeColumn($kind), $before, $window, $perPage, function (Builder $query) use ($kind, $viewer, $terms): void {
            $this->readable($query, $kind, $viewer);
            $this->match($query, $kind, $terms);
        });

        return SearchWindow::hydrate($page, $this->rows($kind));
    }

    /**
     * The best of one window, up to three pages of it: a rank has no place to read on from inside the window.
     *
     * @param  Builder<covariant Model>  $rows
     * @param  list<array<string, float>>  $units
     * @return SearchPage<Model>
     */
    private function ranked(Builder $rows, string $index, Member $viewer, SearchKind $kind, array $units, ?StreamCursor $before, int $window): SearchPage
    {
        $column = self::timeColumn($kind);
        $edge = SearchWindow::cut($rows, $index, $column, $before, $window);
        $this->readable($rows, $kind, $viewer);
        $talk = $kind === SearchKind::Talk;
        $title = match ($kind) {
            SearchKind::Diary => 'title', SearchKind::Topic, SearchKind::Event => 'name', default => null
        };
        $found = $rows->toBase()->select(array_filter(['id', $title, 'body', "{$column} as at", $talk ? 'group_id as room' : null]))->get()->all();
        $places = [];
        foreach ($found as $i => $row) {
            $row->text = $title === null ? $row->body : $row->{$title}."\x01".$row->body;
            $places[$row->id] = $i;
        }

        if (! $talk && $found !== []) {
            [$table, $key] = match ($kind) {
                SearchKind::Diary => ['diary_comments', 'diary_id'],
                SearchKind::Timeline => ['timeline_posts', 'in_reply_to_id'],
                SearchKind::Topic => ['group_topic_comments', 'group_topic_id'],
                SearchKind::Event => ['group_event_comments', 'group_event_id'],
            };
            foreach (DB::table($table)->whereBetween($key, [min(array_keys($places)), max(array_keys($places))])->select([$key.' as entry', 'body'])->cursor() as $comment) {
                if (isset($places[$comment->entry])) {
                    $row = $found[$places[$comment->entry]];
                    $row->beside = ($row->beside ?? '')."\x01".$comment->body;
                }
            }
        }

        $ids = RankedWindow::best($found, $units, 3 * self::PER_PAGE, $talk);
        $models = $rows->getModel()->newQuery()->whereKey($ids)->get(['id', $column])->keyBy('id');

        return new SearchPage(new Collection(array_map(fn (int $id): Model => $models[$id], $ids)), $edge, $edge?->at);
    }

    /**
     * What one request of the screen or of the MCP tool answers with ({@see ReadOn}).
     *
     * @param  non-empty-list<string>  $terms
     * @return SearchPage<Model>
     */
    public function readOn(Member $viewer, SearchKind $kind, array $terms, ?StreamCursor $before): SearchPage
    {
        return ReadOn::from($before, self::PER_PAGE, fn (?StreamCursor $from, int $rows): SearchPage => $this($viewer, $kind, $terms, $from, perPage: $rows));
    }

    private static function timeColumn(SearchKind $kind): string
    {
        return match ($kind) {
            SearchKind::Topic, SearchKind::Event => 'bumped_at',
            default => 'created_at',
        };
    }

    /**
     * The kind's rows, and the index on its time.
     *
     * @return array{Builder<covariant Model>, string}
     */
    private function axis(SearchKind $kind, Member $viewer): array
    {
        return match ($kind) {
            SearchKind::Diary => [
                Diary::query()->when(DiarySearch::periodLowerBound(), fn (Builder $q, $lower) => $q->where('created_at', '>=', $lower)),
                'diaries_created_at_id_index',
            ],
            SearchKind::Timeline => [TimelinePost::query()->whereNull('in_reply_to_id'), TimelinePost::TIME_AXIS_INDEX],
            SearchKind::Topic => [GroupTopic::query(), 'group_topics_bumped_at_id_index'],
            SearchKind::Event => [GroupEvent::query(), 'group_events_bumped_at_id_index'],
            SearchKind::Group => [Group::query(), 'groups_created_at_id_index'],
            // The ids are read first: given the membership as a subquery, an engine takes the index by group
            // alone and reads each talk whole. A joined talk is always readable (GroupTalkAccess).
            SearchKind::Talk => [
                GroupMessage::query()->whereIn('group_id', DB::table('group_members')->where('member_id', $viewer->getKey())->pluck('group_id')),
                'group_messages_group_id_created_at_id_member_id_index',
            ],
        };
    }

    /** @param  Builder<covariant Model>  $query */
    private function readable(Builder $query, SearchKind $kind, Member $viewer): void
    {
        match ($kind) {
            SearchKind::Diary => DiaryVisibilityScope::applyFeed($query, $viewer),
            SearchKind::Timeline => TimelineFeedScope::apply($query, $viewer),
            SearchKind::Topic, SearchKind::Event => BoardReadScope::apply($query, $viewer),
            // The group list shows every group to every member, and a talk applies no per-row filter.
            SearchKind::Group, SearchKind::Talk => null,
        };
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  list<string>  $terms
     */
    private function match(Builder $query, SearchKind $kind, array $terms): void
    {
        foreach ($terms as $term) {
            $query->where(fn (Builder $q) => match ($kind) {
                SearchKind::Diary => SearchCollation::orWhereBodyContains(SearchCollation::whereContains($q, 'title', $term), $term),
                SearchKind::Topic, SearchKind::Event => SearchCollation::orWhereBodyContains(SearchCollation::whereContains($q, 'name', $term), $term),
                SearchKind::Timeline, SearchKind::Talk => SearchCollation::whereContains($q, 'body', $term),
                SearchKind::Group => SearchCollation::whereContains($q, 'name', $term),
            });
        }
    }

    /**
     * What the rows are drawn with.
     *
     * @return Builder<covariant Model>
     */
    private function rows(SearchKind $kind): Builder
    {
        return match ($kind) {
            SearchKind::Diary => Diary::query()->with(['member.avatar.file', 'images.file'])->withCount(['comments', 'pictures']),
            SearchKind::Timeline => TimelinePost::query()->with(['member.avatar.file', 'images.file', 'linkCard.image', 'mentions', 'tags'])->withCount('replies'),
            SearchKind::Topic => GroupTopic::query()->with('group.image')->withCount('comments'),
            SearchKind::Event => GroupEvent::query()->with('group.image')->withCount(['comments', ...GroupEvent::HEADS]),
            SearchKind::Group => Group::query()->with(['category', 'image'])->withCount('members'),
            SearchKind::Talk => GroupMessage::query()->with(['author.avatar.file', 'group']),
        };
    }
}
