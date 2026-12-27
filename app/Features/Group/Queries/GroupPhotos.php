<?php

declare(strict_types=1);

namespace App\Features\Group\Queries;

use App\Features\Group\GroupPhotoCursor;
use App\Features\Group\GroupPhotoPage;
use App\Features\Group\GroupPhotoSource;
use App\Files\ImageSpec;
use App\Models\Group;
use App\Models\GroupEventComment;
use App\Models\GroupTopicComment;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;

/**
 * The posts of a group that carry a picture, newest first by when they were posted: a comment on an old
 * topic does not make the topic's pictures new. Each source is read only when the caller says its section
 * is open to the viewer (docs/internals/group-boards.md, "Photos").
 */
class GroupPhotos
{
    /** @param  array{talk: bool, topic: bool, event: bool}  $open  GroupPlace::openSections() */
    public function __invoke(Group $group, array $open, ?GroupPhotoCursor $before, int $posts): GroupPhotoPage
    {
        $found = [];
        foreach (GroupPhotoSource::cases() as $source) {
            if (! $open[$source->section()]) {
                continue;
            }
            $page = StreamQuery::older($this->posts($group, $source)->select(['id', 'created_at']), $before?->in($source), $posts + 1);
            foreach ($page->rows as $post) {
                $found[] = ['source' => $source, 'post' => $post];
            }
        }

        usort($found, fn (array $a, array $b): int => $b['post']->created_at <=> $a['post']->created_at
            ?: $b['post']->getKey() <=> $a['post']->getKey()
            ?: strcmp($a['source']->value, $b['source']->value));

        $more = count($found) > $posts;
        $found = array_slice($found, 0, $posts);
        $last = end($found);

        return new GroupPhotoPage($this->load($group, $found), $more ? new GroupPhotoCursor(StreamCursor::of($last['post']), $last['source']) : null);
    }

    /**
     * The newest posts of one source that carry a picture. Its newest posts are gone through first, by the index
     * alone. Where they do not hold enough, the engine is left to start from the pictures: a long talk
     * with three of them would be gone through whole on each visit.
     *
     * @param  int  $window  how many of the newest posts are gone through
     * @return list<Model>
     */
    public function newest(Group $group, GroupPhotoSource $source, int $posts, int $window = 2000): array
    {
        $cut = fn (Builder $query): Collection => $query->select(['id', 'created_at'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit($posts)->get();
        $edge = $this->of($group, $source)->select('created_at')
            ->orderByDesc('created_at')->orderByDesc('id')->offset($window)->first()?->getRawOriginal('created_at');

        $found = $cut($this->posts($group, $source)->when($edge !== null, fn (Builder $query) => $query->where('created_at', '>=', $edge)));
        if ($edge !== null && $found->count() < $posts) {
            $found = $cut($this->of($group, $source)->whereHas('pictures'));
        }

        return array_column($this->load($group, $found->map(fn (Model $post): array => ['source' => $source, 'post' => $post])->all()), 'post');
    }

    /** @return Builder<covariant Model> every post of the source */
    private function of(Group $group, GroupPhotoSource $source): Builder
    {
        return match ($source) {
            GroupPhotoSource::Talk => $group->messages()->getQuery(),
            GroupPhotoSource::Topic => $group->topics()->getQuery(),
            GroupPhotoSource::Event => $group->events()->getQuery(),
            GroupPhotoSource::TopicComment => GroupTopicComment::query()->whereIn('group_topic_id', $group->topics()->select('id')),
            GroupPhotoSource::EventComment => GroupEventComment::query()->whereIn('group_event_id', $group->events()->select('id')),
        };
    }

    /** @return Builder<covariant Model> those that carry a picture */
    private function posts(Group $group, GroupPhotoSource $source): Builder
    {
        $query = $this->of($group, $source);

        $images = $query->getModel()->images();
        $table = $images->getRelated()->getTable();
        $post = $images->getQualifiedForeignKeyName();
        $pictures = $images->getRelated()->newQuery()
            ->join('files', fn (JoinClause $join) => $join->on('files.id', '=', "{$table}.file_id")->whereIn('files.type', ImageSpec::rasterMimes()));

        // No index orders a group's comments by time, so theirs are found from the pictures, at the price
        // of all of them on the site at worst. The others walk the group's own axis: the value, unlike an EXISTS, keeps
        // MySQL from turning that into a join and a sort of every picture in the group.
        return $source->isComment()
            ? $query->whereIn($query->getModel()->getQualifiedKeyName(), $pictures->select($post))
            : $query->where($pictures->select('files.id')->whereColumn($post, $query->getModel()->getQualifiedKeyName())->limit(1), '!=', null);
    }

    /**
     * The rows in full, with what drawing one asks for: its pictures, the group it was read through, and
     * for a comment its thread and the number of comments after it there. One deleted since is left out.
     *
     * @param  list<array{source: GroupPhotoSource, post: Model}>  $found
     * @return list<array{source: GroupPhotoSource, post: Model}>
     */
    private function load(Group $group, array $found): array
    {
        $posts = [];
        foreach (GroupPhotoSource::cases() as $source) {
            $rows = array_column(array_filter($found, fn (array $row): bool => $row['source'] === $source), 'post');
            if ($rows === []) {
                continue;
            }
            $query = $rows[0]->newQuery()->with('images.file')->whereKey(array_map(fn (Model $row) => $row->getKey(), $rows));
            $posts[$source->value] = match ($source) {
                GroupPhotoSource::TopicComment => $this->withNewer($query->with('topic'), 'group_topic_id')->get()->each(fn (GroupTopicComment $comment) => $comment->topic->setRelation('group', $group)),
                GroupPhotoSource::EventComment => $this->withNewer($query->with('event'), 'group_event_id')->get()->each(fn (GroupEventComment $comment) => $comment->event->setRelation('group', $group)),
                default => $query->get()->each->setRelation('group', $group),
            };
        }

        return array_values(array_filter(array_map(fn (array $row): ?array => ($post = $posts[$row['source']->value]->find($row['post']->getKey())) === null
            ? null
            : ['source' => $row['source'], 'post' => $post], $found)));
    }

    /**
     * @param  Builder<covariant Model>  $comments
     * @return Builder<covariant Model>
     */
    private function withNewer(Builder $comments, string $threadKey): Builder
    {
        $table = $comments->getModel()->getTable();

        return $comments->select("{$table}.*")->selectSub(
            $comments->getModel()->newQuery()->from($table, 'newer')->selectRaw('count(*)')
                ->whereColumn("newer.{$threadKey}", "{$table}.{$threadKey}")
                ->whereColumn('newer.id', '>', "{$table}.id"),
            'newer_count',
        );
    }
}
