<?php

declare(strict_types=1);

namespace App\Features\Offline;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * For posts and groups, a text that is another one after anything shown with them has changed.
 *
 * It counts what hangs on each thing, from the rows themselves. Nothing that writes has to know of it, so a write by any
 * way is seen; the price is some eighty small queries.
 */
final class PageNumbers
{
    public const string DIARY = 'diary';

    public const string TOPIC = 'topic';

    public const string EVENT = 'event';

    public const string TIMELINE = 'timeline';

    public const string GROUP = 'group';

    /** kind => table of the post, of its pictures, its key there, table of the comments, key there, alias of the post and of a comment */
    private const array POSTS = [
        self::DIARY => ['diaries', 'diary_images', 'diary_id', 'diary_comments', 'diary_id', 'diary', 'diaryComment'],
        self::TOPIC => ['group_topics', 'group_topic_images', 'post_id', 'group_topic_comments', 'group_topic_id', 'groupTopic', 'groupTopicComment'],
        self::EVENT => ['group_events', 'group_event_images', 'post_id', 'group_event_comments', 'group_event_id', 'groupEvent', 'groupEventComment'],
        self::TIMELINE => ['timeline_posts', 'timeline_post_images', 'timeline_post_id', 'timeline_posts', 'in_reply_to_id', 'timelinePost', 'timelinePost'],
    ];

    /**
     * @param  array<string, list<int>>  $things  ids by kind, all of which the viewer may read
     * @return array<string, array<int, string>> the same ids
     */
    public function of(array $things): array
    {
        $numbers = [];
        foreach ($things as $kind => $ids) {
            if ($ids !== []) {
                $parts = $kind === self::GROUP ? $this->groups($ids) : $this->posts($kind, $ids);
                foreach ($ids as $id) {
                    $numbers[$kind][$id] = implode('|', array_map(fn (array $part): string => $part[$id] ?? '', $parts));
                }
            }
        }

        return $numbers;
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<int, string>>
     */
    private function posts(string $kind, array $ids): array
    {
        [$table, $images, $of, $comments, $key, $post, $comment] = self::POSTS[$kind];
        $said = fn (): Builder => DB::table($comments)->whereIn($key, $ids);
        $under = fn (string $table, string $type, string $id): Builder => DB::table($table)->join($comments, "$comments.id", '=', "$table.$id")->where("$table.$type", $comment)->whereIn("$comments.$key", $ids);
        $votes = fn (): Builder => DB::table('poll_votes')->join('polls', 'polls.id', '=', 'poll_votes.poll_id');

        $parts = [
            self::tally(DB::table($table)->whereIn('id', $ids), 'id', 'updated_at'),
            self::tally(DB::table($table)->whereIn('id', $ids)->whereNotNull('link_card_id'), 'id', 'link_card_id'),
            self::tally(DB::table($table)->whereIn('id', $ids)->whereNotNull('hidden_link_card_id'), 'id', 'hidden_link_card_id'),
            // An edit that only takes a picture away does not touch the post.
            self::tally(DB::table($images)->whereIn($of, $ids), $of),
            self::tally($said(), $key),
            // One whose author has left stays, without a name.
            self::tally($said()->whereNull('member_id'), $key),
            self::tally($said()->whereNotNull('link_card_id'), $key),
            self::tally($said()->whereNotNull('hidden_link_card_id'), $key),
            self::tally(DB::table('reactions')->where('reactable_type', $post)->whereIn('reactable_id', $ids), 'reactable_id'),
            self::tally($under('reactions', 'reactable_type', 'reactable_id'), "$comments.$key", 'reactions.id'),
            self::tally(DB::table('polls')->where('pollable_type', $post)->whereIn('pollable_id', $ids), 'pollable_id'),
            self::tally(DB::table('polls')->where('pollable_type', $post)->whereIn('pollable_id', $ids)->whereNotNull('closed_at'), 'pollable_id'),
            self::tally($under('polls', 'pollable_type', 'pollable_id'), "$comments.$key", 'polls.id'),
            self::tally($under('polls', 'pollable_type', 'pollable_id')->whereNotNull('polls.closed_at'), "$comments.$key", 'polls.id'),
            self::tally($votes()->where('polls.pollable_type', $post)->whereIn('polls.pollable_id', $ids), 'polls.pollable_id', 'poll_votes.id'),
            self::tally($votes()->join($comments, "$comments.id", '=', 'polls.pollable_id')->where('polls.pollable_type', $comment)->whereIn("$comments.$key", $ids), "$comments.$key", 'poll_votes.id'),
        ];
        if ($kind === self::TIMELINE) {
            $parts[] = self::tally($said()->whereNotNull('edited_at'), $key, 'updated_at');
            // Of a name whose member has left only this tells.
            $parts[] = self::tally(DB::table('timeline_post_mentions')->whereIn('timeline_post_id', $ids), 'timeline_post_id');
            $parts[] = self::tally(DB::table('timeline_post_mentions as m')->join('timeline_posts as p', 'p.id', '=', 'm.timeline_post_id')->whereIn('p.in_reply_to_id', $ids), 'p.in_reply_to_id', 'm.id');
        }
        if ($kind === self::EVENT) {
            foreach (['group_event_members', 'group_event_waits', 'group_event_non_members', 'group_event_slots'] as $list) {
                $parts[] = self::tally(DB::table($list)->whereIn('group_event_id', $ids), 'group_event_id', 'updated_at');
            }
        }
        if ($kind === self::TOPIC || $kind === self::EVENT) {
            $parts[] = self::tally(DB::table($table)->whereIn('id', $ids)->whereNull('member_id'), 'id');
        }

        return $parts;
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<int, string>>
     */
    private function groups(array $ids): array
    {
        $parts = [
            self::tally(DB::table('group_covers')->whereIn('group_id', $ids), 'group_id'),
            self::tally(DB::table('group_calendar_entries')->whereIn('group_id', $ids), 'group_id', 'updated_at'),
            // Of a message taken back only a lower count tells, when it was not the newest.
            self::tally(DB::table('group_message_images as i')->join('group_messages as p', 'p.id', '=', 'i.group_message_id')->whereIn('p.group_id', $ids), 'p.group_id', 'i.id'),
        ];
        foreach (['group_event_members', 'group_event_waits', 'group_event_non_members'] as $list) {
            $parts[] = self::tally(DB::table("$list as i")->join('group_events as p', 'p.id', '=', 'i.group_event_id')->whereIn('p.group_id', $ids), 'p.group_id', 'i.id');
        }
        foreach (['topic', 'event'] as $board) {
            $posts = fn (): Builder => DB::table("group_{$board}s")->whereIn('group_id', $ids);
            $parts[] = self::tally($posts(), 'group_id', 'bumped_at');
            $parts[] = self::tally($posts(), 'group_id', 'updated_at');
            $parts[] = self::tally($posts()->whereNull('member_id'), 'group_id');
            $parts[] = self::tally(DB::table("group_{$board}_images as i")->join("group_{$board}s as p", 'p.id', '=', 'i.post_id')->whereIn('p.group_id', $ids), 'p.group_id', 'i.id');
            $parts[] = self::tally(DB::table("group_{$board}_comments as c")->join("group_{$board}s as p", 'p.id', '=', "c.group_{$board}_id")->whereIn('p.group_id', $ids), 'p.group_id', 'c.id');
            $parts[] = self::tally(DB::table("group_{$board}_comment_images as i")->join("group_{$board}_comments as c", 'c.id', '=', 'i.post_id')->join("group_{$board}s as p", 'p.id', '=', "c.group_{$board}_id")->whereIn('p.group_id', $ids), 'p.group_id', 'i.id');
        }

        return $parts;
    }

    /**
     * How many there are and the newest: one added raises the second, one taken away lowers the first. A time is only as
     * fine as a second, so one of just now is not trusted: the page is then read once more the next time.
     *
     * @return array<int, string>
     */
    public static function tally(Builder $rows, string $of, string $newest = 'id'): array
    {
        $just = now()->utc()->subSeconds(2)->toDateTimeString();

        return $rows->groupBy($of)->selectRaw("$of as tally_of, count(*) as tally_count, max($newest) as tally_newest")->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->tally_of => $row->tally_count.'/'.$row->tally_newest.(is_string($row->tally_newest) && $row->tally_newest > $just ? '/'.hrtime(true) : '')])->all();
    }
}
