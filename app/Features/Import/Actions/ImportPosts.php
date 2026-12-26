<?php

declare(strict_types=1);

namespace App\Features\Import\Actions;

use App\Database\StoredTime;
use App\Features\Group\BoardBumpedAt;
use App\Features\Import\ImportedPost;
use App\Features\Import\Origin;
use App\Features\Import\PostKind;
use App\Models\GroupTopic;
use App\Models\ImportedAuthor;
use App\Models\ImportedGroup;
use App\Support\BodyFormat;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes posts as they were written elsewhere: no notice, no mail, no link card read ahead, as nobody is writing now.
 * One already brought in is passed over, so a run that broke off is run again, and a later file adds only what is new.
 */
class ImportPosts
{
    /** Rows of one INSERT, under the 999 bound parameters SQLite before 3.32 takes. */
    private const int INSERT_ROWS = 100;

    /**
     * @param  list<ImportedPost>  $posts  in the order they were written, a topic before its comments
     * @return int how many were new
     *
     * @throws ValidationException when a comment is on a topic that was never brought in
     */
    public function __invoke(ImportedGroup $import, array $posts): int
    {
        return DB::transaction(function () use ($import, $posts): int {
            // One writer at a time: two tabs importing one file would both find a post missing.
            $locked = ImportedGroup::query()->whereKey($import->getKey())->lockForUpdate()->firstOrFail();
            $known = self::known($locked, array_column($posts, 'origin'));
            $new = [];
            foreach ($posts as $post) {
                if (! array_key_exists($post->origin, $known) && ! isset($new[$post->origin])) {
                    $new[$post->origin] = $post;
                }
            }
            if ($new === []) {
                return 0;
            }

            $authors = self::authors($locked, $new);
            $known += self::known($locked, array_values(array_filter(array_column($new, 'parent'))));
            $numbers = self::numbers($known, $new);
            $added = 0;

            foreach ($new as $post) {
                $at = StoredTime::format($post->at);
                $author = $authors[Origin::author($locked->source, $post->authorId)];
                $row = [
                    'member_id' => $author->member_id,
                    'imported_author_id' => $author->getKey(),
                    'body' => $post->body,
                    'created_at' => $at,
                    'updated_at' => $at,
                ];
                if ($post->kind === PostKind::Comment) {
                    if (! array_key_exists((string) $post->parent, $known)) {
                        throw ValidationException::withMessages(['posts' => __('A comment is on a %topic% that is not here.')]);
                    }
                    $topic = $known[$post->parent];
                    // On a topic deleted here: kept as deleted with it.
                    if ($topic === null) {
                        $known[$post->origin] = null;

                        continue;
                    }
                    $numbers[$topic] = ($numbers[$topic] ?? 0) + 1;
                    $row += ['group_topic_id' => $topic, 'number' => $numbers[$topic]];
                } else {
                    $row += ['group_id' => $locked->group_id, ...($post->kind === PostKind::Topic
                        ? ['name' => $post->title, 'format' => BodyFormat::Plain->value, 'bumped_at' => $at]
                        : ['in_reply_to_id' => $post->parent === null ? null : $known[$post->parent] ?? null])];
                }
                // One by one, for the ids: other posts name them, and within one second they keep the order.
                $known[$post->origin] = (int) DB::table($post->kind->table())->insertGetId($row);
                $added++;
            }
            foreach (array_keys($numbers) as $topic) {
                BoardBumpedAt::settle((new GroupTopic)->forceFill(['id' => $topic]));
            }
            foreach (array_chunk($new, self::INSERT_ROWS) as $part) {
                DB::table('imported_posts')->insert(array_map(static fn (ImportedPost $post): array => [
                    'imported_group_id' => $locked->getKey(),
                    'origin' => $post->origin,
                    ...array_fill_keys(array_map(static fn (PostKind $kind): string => $kind->column(), PostKind::cases()), null),
                    $post->kind->column() => $known[$post->origin],
                ], $part));
            }
            $locked->touch();

            return $added;
        }, attempts: 3);
    }

    /**
     * @param  list<string>  $origins
     * @return array<string, int|null> ids of the posts; null for one deleted here since
     */
    private static function known(ImportedGroup $import, array $origins): array
    {
        return $origins === [] ? [] : DB::table('imported_posts')
            ->where('imported_group_id', $import->getKey())
            ->whereIn('origin', array_values(array_unique($origins)))
            ->get(['origin', ...array_map(static fn (PostKind $kind): string => $kind->column(), PostKind::cases())])
            ->mapWithKeys(static function (object $row): array {
                $id = $row->group_message_id ?? $row->group_topic_id ?? $row->group_topic_comment_id;

                return [$row->origin => $id === null ? null : (int) $id];
            })
            ->all();
    }

    /**
     * The number each topic's comments have come to, with the topics locked as CreateTopicComment locks one.
     *
     * @param  array<string, int|null>  $known
     * @param  array<string, ImportedPost>  $posts
     * @return array<int, int> by topic id
     */
    private static function numbers(array $known, array $posts): array
    {
        $topics = [];
        foreach ($posts as $post) {
            $topic = $post->kind === PostKind::Comment ? $known[$post->parent] ?? null : null;
            if ($topic !== null) {
                $topics[$topic] = $topic;
            }
        }
        if ($topics === []) {
            return [];
        }
        sort($topics);
        GroupTopic::query()->toBase()->whereIn('id', $topics)->orderBy('id')->lockForUpdate()->pluck('id');

        return DB::table('group_topic_comments')->whereIn('group_topic_id', $topics)->groupBy('group_topic_id')
            ->selectRaw('group_topic_id, max(number) as last')->pluck('last', 'group_topic_id')->map(static fn (int|string $last): int => (int) $last)->all();
    }

    /**
     * @param  array<string, ImportedPost>  $posts
     * @return array<string, ImportedAuthor> by origin
     */
    private static function authors(ImportedGroup $import, array $posts): array
    {
        $names = [];
        foreach ($posts as $post) {
            $names[Origin::author($import->source, $post->authorId)] = $post->authorName;
        }
        $now = StoredTime::format(now());
        foreach (array_chunk($names, self::INSERT_ROWS, preserve_keys: true) as $part) {
            DB::table('imported_authors')->insertOrIgnore(array_map(static fn (string $origin, string $name): array => [
                'origin' => $origin, 'name' => $name, 'created_at' => $now, 'updated_at' => $now,
            ], array_keys($part), $part));
        }

        // Shared, so that a link made now waits for these posts and takes them along.
        return ImportedAuthor::query()->whereIn('origin', array_keys($names))->sharedLock()->get()->keyBy('origin')->all();
    }
}
