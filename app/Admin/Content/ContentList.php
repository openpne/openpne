<?php

declare(strict_types=1);

namespace App\Admin\Content;

use App\Admin\Lists\AdminList;
use App\Admin\Lists\CollatedSearch;
use App\Admin\Lists\IdSearch;
use App\Admin\Lists\ListFilter;
use App\Admin\Members\MemberListScreen;
use App\Features\Diary\DiaryTitle;
use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use App\Models\GroupTopic;
use App\Models\TimelinePost;
use App\Support\BodyText;
use App\Support\Database\SearchCollation;
use App\Support\Visibility;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One tab of the posts. A title or the opening of a comment stands for what was written; the body is searched, and
 * read one post at a time (PostReading).
 *
 * @extends AdminList<Model>
 */
final class ContentList extends AdminList
{
    /** Set from a link only: one post, and what hangs on one. */
    public const string ID_FILTER = 'id';

    public const string PARENT_FILTER = 'of';

    public const string MEMBER_FILTER = 'member';

    /** In display width, where a full-width character counts as two. */
    private const int NAME_WIDTH = 120;

    public function __construct(private readonly ContentKind $kind) {}

    /** How many of this kind the member wrote. */
    public function countBy(string $memberId): int
    {
        return self::byMember($this->kind->query(), $memberId)->count();
    }

    /**
     * @param  Builder<*>  $query
     * @return Builder<*>
     */
    private static function byMember(Builder $query, string $id): Builder
    {
        return $query->whereHas('member', static fn (Builder $of) => IdSearch::exact()($of, $id));
    }

    /** @return list<string> the columns this kind has, in the order they stand */
    public function columns(): array
    {
        return match ($this->kind) {
            ContentKind::Diaries, ContentKind::Timeline => ['id', 'text', 'member', 'visibility', 'comments', 'created_at'],
            ContentKind::Topics => ['id', 'text', 'group', 'member', 'comments', 'created_at'],
            ContentKind::Events => ['id', 'text', 'group', 'member', 'open_date', 'participants', 'comments', 'created_at'],
            ContentKind::DiaryComments, ContentKind::TimelineReplies => ['id', 'text', 'parent', 'member', 'created_at'],
            ContentKind::TopicComments, ContentKind::EventComments => ['id', 'text', 'parent', 'group', 'member', 'created_at'],
            ContentKind::Participants => ['id', 'member', 'parent', 'group', 'created_at'],
        };
    }

    protected function query(): Builder
    {
        $query = $this->kind->query()->with('member:id,name');

        return match ($this->kind) {
            ContentKind::Diaries => $query->withCount('comments'),
            ContentKind::Topics => $query->with('group:id,name')->withCount('comments'),
            ContentKind::Events => $query->with('group:id,name')->withCount(['comments', 'eventMembers']),
            ContentKind::Timeline => $query->withCount('replies as comments_count'),
            ContentKind::DiaryComments => $query->with('diary'),
            ContentKind::TimelineReplies => $query->with('parent'),
            ContentKind::TopicComments => $query->with(['topic:id,name,group_id', 'topic.group:id,name']),
            ContentKind::EventComments, ContentKind::Participants => $query->with(['event:id,name,group_id', 'event.group:id,name']),
        };
    }

    protected function searches(): array
    {
        return [IdSearch::exact(), CollatedSearch::on('member.name'), ...match ($this->kind) {
            ContentKind::Diaries => [CollatedSearch::on('title'), self::whereReadable(Diary::class, 'id', CollatedSearch::on('body'))],
            ContentKind::Timeline => [self::whereReadable(TimelinePost::class, 'id', CollatedSearch::on('body'))],
            ContentKind::Topics, ContentKind::Events => [CollatedSearch::onEither('name', 'body'), CollatedSearch::on('group.name')],
            ContentKind::DiaryComments => [CollatedSearch::on('diary.title'), self::whereReadable(Diary::class, 'diary_id', CollatedSearch::onEither('body', 'diary.body'))],
            ContentKind::TimelineReplies => [self::whereReadable(TimelinePost::class, 'in_reply_to_id', CollatedSearch::onEither('body', 'parent.body'))],
            ContentKind::TopicComments => [CollatedSearch::on('body'), CollatedSearch::on('topic.name'), CollatedSearch::on('topic.group.name')],
            ContentKind::EventComments => [CollatedSearch::on('body'), CollatedSearch::on('event.name'), CollatedSearch::on('event.group.name')],
            ContentKind::Participants => [CollatedSearch::on('event.name'), CollatedSearch::on('event.group.name')],
        }];
    }

    /**
     * As PostReading::allows() has it: a search must not tell what is in a post that cannot be read here.
     *
     * @param  class-string<Diary|TimelinePost>  $of  what the visibility is held by
     * @param  string  $key  the column that names it
     * @param  Closure(Builder<*>, string): Builder<*>  $matches
     * @return Closure(Builder<*>, string): Builder<*>
     */
    private static function whereReadable(string $of, string $key, Closure $matches): Closure
    {
        return static fn (Builder $query, string $search): Builder => $query
            ->whereNotIn($query->qualifyColumn($key), $of::query()->select('id')->where('visibility', Visibility::Private))
            ->where(static fn (Builder $either) => $matches($either, $search));
    }

    protected function sorts(): array
    {
        $by = static fn (string $column): Closure => static fn (Builder $query, string $direction) => $query->orderBy($column, $direction);
        $table = (new ($this->kind->model()))->getTable();
        $byName = static fn (string $of, string $key): Closure => static fn (Builder $query, string $direction) => SearchCollation::orderBy(
            $query,
            DB::table($of)->select("{$of}.name")->whereColumn("{$of}.id", "{$table}.{$key}"),
            $direction,
        );

        return [
            'id' => $by('id'),
            'created_at' => $by('created_at'),
            'member' => $byName('members', 'member_id'),
            ...match ($this->kind) {
                ContentKind::Diaries, ContentKind::Timeline => ['comments' => $by('comments_count')],
                ContentKind::Topics => ['comments' => $by('comments_count'), 'group' => $byName('groups', 'group_id')],
                ContentKind::Events => [
                    'comments' => $by('comments_count'), 'group' => $byName('groups', 'group_id'),
                    'open_date' => $by('open_date'), 'participants' => $by('event_members_count'),
                ],
                default => [],
            },
        ];
    }

    /** @return list<string> */
    public function sortable(): array
    {
        return array_keys($this->sorts());
    }

    protected function filters(): array
    {
        $filters = [
            ListFilter::fromLink(self::ID_FILTER, 'ID', IdSearch::exact()),
            ListFilter::fromLink(self::MEMBER_FILTER, __('Member ID'), self::byMember(...)),
        ];
        $parent = $this->kind->parent();
        if ($parent !== null) {
            $filters[] = ListFilter::fromLink(
                self::PARENT_FILTER,
                $parent->label(),
                fn (Builder $query, string $id) => $query->whereHas($this->relation(), fn (Builder $of) => IdSearch::exact()($of, $id)),
            );
        }
        if (in_array($this->kind, [ContentKind::Diaries, ContentKind::Timeline], true)) {
            $timeline = $this->kind === ContentKind::Timeline;
            $tiers = array_filter(Visibility::cases(), static fn (Visibility $case): bool => ! $timeline || $case !== Visibility::Open);
            $filters[] = ListFilter::choice(
                'visibility',
                __('Visibility'),
                array_column(array_map(static fn (Visibility $case): array => [$case->value, __($case->label())], $tiers), 1, 0),
                fn (Builder $query, string $value) => $timeline && (int) $value === Visibility::Members->value
                    ? $query->where('visibility', '<=', $value) // TimelinePost::audience()
                    : $query->where('visibility', $value),
            );
        }

        return $filters;
    }

    protected function row(Model $record): array
    {
        $parent = $this->kind->parent() === null ? null : $record->getRelation($this->relation());
        $post = $parent ?? $record;
        $group = $post instanceof Diary || $post instanceof TimelinePost ? null : $post->group;

        return [
            'id' => (int) $record->getKey(),
            'text' => self::name($record),
            'readUrl' => PostReading::allows($record) ? route('admin.posts.read', [$this->kind->value, $record->getKey()]) : null,
            'member' => $record->member === null ? null : [ // null once the author has withdrawn
                'name' => $record->member->name,
                'url' => MemberListScreen::urlFor($record->member),
            ],
            'group' => $group?->name,
            'parent' => $parent === null ? null : [
                'name' => self::name($parent),
                'url' => ContentScreen::urlFor($this->kind->parent(), [self::ID_FILTER => $parent->getKey()]),
            ],
            'visibility' => match (true) {
                $record instanceof Diary => __($record->visibility->label()),
                $this->kind === ContentKind::Timeline => __($record->audience()->label()),
                default => null,
            },
            'openDate' => $record instanceof GroupEvent ? $record->open_date?->format('Y-m-d') : null,
            'comments' => $this->hanging($record, 'comments_count', match ($this->kind) {
                ContentKind::Diaries => ContentKind::DiaryComments,
                ContentKind::Timeline => ContentKind::TimelineReplies,
                ContentKind::Topics => ContentKind::TopicComments,
                default => ContentKind::EventComments,
            }),
            'participants' => $this->hanging($record, 'event_members_count', ContentKind::Participants),
            'createdAt' => self::time($record->created_at),
        ];
    }

    /** @return array{count: int, url: string}|null */
    private function hanging(Model $record, string $count, ContentKind $kind): ?array
    {
        $value = $record->getAttributes()[$count] ?? null;

        return $value === null ? null : ['count' => (int) $value, 'url' => ContentScreen::urlFor($kind, [self::PARENT_FILTER => $record->getKey()])];
    }

    private function relation(): string
    {
        return match ($this->kind) {
            ContentKind::DiaryComments => 'diary',
            ContentKind::TimelineReplies => 'parent',
            ContentKind::TopicComments => 'topic',
            default => 'event',
        };
    }

    /** Cut as a list needs it, since a title may be as long as a body; never blank, so that there is something to press. */
    private static function name(Model $record): string
    {
        $name = Str::trim(match (true) {
            // The label of one without a title is the opening of its body.
            $record instanceof Diary => PostReading::allows($record) ? DiaryTitle::label($record) : DiaryTitle::own($record),
            $record instanceof GroupTopic, $record instanceof GroupEvent => (string) $record->name,
            $record instanceof GroupEventMember => (string) $record->member?->name,
            ! PostReading::allows($record) => $record instanceof TimelinePost ? '' : __('Comment'),
            default => BodyText::excerpt(Str::trim((string) $record->getAttribute('body')), self::NAME_WIDTH),
        });

        // A timeline post may be a picture alone, and has no title to be without.
        $blank = match (true) {
            ! $record instanceof TimelinePost => __('Untitled'),
            $record->in_reply_to_id === null => __('%Activity% post'),
            default => __('%Activity% reply'),
        };

        return $name === '' ? $blank : mb_strimwidth($name, 0, self::NAME_WIDTH, '…');
    }
}
