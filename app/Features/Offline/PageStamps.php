<?php

declare(strict_types=1);

namespace App\Features\Offline;

use App\Features\Diary\DiaryVisibilityScope;
use App\Features\Diary\Queries\ListRecentDiaries;
use App\Features\GroupTalk\Queries\JoinedTalkRooms;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * For the pages a device keeps, a short text that changes when the page does, so that it reads again only what changed.
 *
 * It need not see everything: a page is read again within a day whatever its stamp says (sw-offline.js), which is when a
 * new name or face of an author arrives. It must see what someone took away: a post, a comment, a reaction, a reader's
 * right. A page the viewer may no longer open has no stamp here and the device asks for it, to be refused.
 */
final class PageStamps
{
    private const int EACH = 20;

    public function __construct(private readonly ListRecentDiaries $diaries, private readonly JoinedTalkRooms $rooms) {}

    /**
     * @param  list<string>  $named  addresses the device asks about beside the latest
     * @return array<string, string>
     */
    public function __invoke(Member $viewer, array $named): array
    {
        $groups = $this->rooms->ordered($viewer)->limit(self::EACH)->get();

        return [
            ...(Feature::Group->enabled() ? $this->groups($viewer, $groups) : []),
            ...(Feature::Diary->enabled() ? $this->diaries($viewer, $this->ids($named, 'diary')) : []),
            ...(Feature::GroupTopic->enabled() ? $this->board($viewer, GroupTopic::class, 'topics', 'group_topic_comments', 'group_topic_id', 'groupTopic', $this->ids($named, 'topics')) : []),
            ...(Feature::GroupEvent->enabled() ? $this->board($viewer, GroupEvent::class, 'events', 'group_event_comments', 'group_event_id', 'groupEvent', $this->ids($named, 'events')) : []),
            ...(Feature::DirectMessage->enabled() ? $this->conversations($viewer) : []),
        ];
    }

    /**
     * @param  list<string>  $named
     * @return list<int>
     */
    private function ids(array $named, string $kind): array
    {
        $ids = [];
        foreach ($named as $address) {
            if (preg_match('#\A/'.$kind.'/(\d{1,18})\z#', $address, $found) === 1) {
                $ids[] = (int) $found[1];
            }
        }

        return $ids;
    }

    /**
     * @param  list<int>  $named
     * @return array<string, string>
     */
    private function diaries(Member $viewer, array $named): array
    {
        $latest = ($this->diaries)($viewer, null, self::EACH)->rows->modelKeys();
        $readable = fn (): Builder => Diary::query()->where(fn (Builder $query) => DiaryVisibilityScope::applyReadable($query, $viewer));
        $diaries = $readable()->whereIn('id', [...$latest, ...$named])->get(['id', 'member_id', 'updated_at', 'visibility', 'link_card_id', 'hidden_link_card_id']);
        // A diary names the ones before and after it.
        $authors = $this->tally($readable()->whereIn('diaries.member_id', $diaries->pluck('member_id')->unique()->all())->toBase(), 'diaries.member_id', 'diaries.updated_at');

        return $this->stamped($diaries, 'diary', 'diary_comments', 'diary_id', 'diary', [$diaries->mapWithKeys(fn (Diary $diary): array => [$diary->id => $authors[$diary->member_id] ?? ''])->all()]);
    }

    /**
     * Of the viewer's groups alone: a board open to all members is asked for as a page without a stamp.
     *
     * @param  class-string<GroupTopic|GroupEvent>  $model
     * @param  list<int>  $named
     * @return array<string, string>
     */
    private function board(Member $viewer, string $model, string $path, string $comments, string $key, string $morph, array $named): array
    {
        $mine = fn (): Builder => $model::query()->whereIn('group_id', DB::table('group_members')->where('member_id', $viewer->getKey())->select('group_id'));
        $latest = $mine()->orderByDesc('bumped_at')->orderByDesc('id')->limit(self::EACH)->pluck('id')->all();
        $posts = $mine()->whereIn('id', [...$latest, ...$named])->get(['id', 'member_id', 'updated_at', 'link_card_id', 'hidden_link_card_id']);

        $also = [];
        if ($model === GroupEvent::class) {
            foreach (['group_event_members', 'group_event_waits', 'group_event_non_members', 'group_event_slots'] as $table) {
                $also[] = $this->tally(DB::table($table)->whereIn('group_event_id', $posts->modelKeys()), 'group_event_id', 'updated_at');
            }
        }

        return $this->stamped($posts, $path, $comments, $key, $morph, $also);
    }

    /**
     * @param  Collection<int, covariant Diary|GroupTopic|GroupEvent>  $posts
     * @param  list<array<int, string>>  $also
     * @return array<string, string>
     */
    private function stamped(Collection $posts, string $path, string $comments, string $key, string $morph, array $also = []): array
    {
        $ids = $posts->modelKeys();
        if ($ids === []) {
            return [];
        }
        $votes = fn (string $type) => DB::table('poll_votes')->join('polls', 'polls.id', '=', 'poll_votes.poll_id')->where('polls.pollable_type', $type);
        $parts = [
            // An edit that only takes a picture away does not touch the post.
            $this->images($posts),
            $this->tally(DB::table($comments)->whereIn($key, $ids), $key),
            // One whose author has left stays, without a name.
            $this->tally(DB::table($comments)->whereIn($key, $ids)->whereNull('member_id'), $key),
            $this->tally(DB::table($comments)->whereIn($key, $ids)->whereNotNull('link_card_id'), $key),
            $this->tally(DB::table($comments)->whereIn($key, $ids)->whereNotNull('hidden_link_card_id'), $key),
            $this->tally(DB::table('reactions')->where('reactable_type', $morph)->whereIn('reactable_id', $ids), 'reactable_id'),
            $this->tally(DB::table('reactions')->join($comments, "$comments.id", '=', 'reactions.reactable_id')->where('reactable_type', $morph.'Comment')->whereIn("$comments.$key", $ids), "$comments.$key", 'reactions.id'),
            $this->tally(DB::table('polls')->where('pollable_type', $morph)->whereIn('pollable_id', $ids), 'pollable_id', 'closed_at'),
            $this->tally(DB::table('polls')->join($comments, "$comments.id", '=', 'polls.pollable_id')->where('polls.pollable_type', $morph.'Comment')->whereIn("$comments.$key", $ids), "$comments.$key", 'polls.id'),
            $this->tally($votes($morph)->whereIn('polls.pollable_id', $ids), 'polls.pollable_id', 'poll_votes.id'),
            $this->tally($votes($morph.'Comment')->join($comments, "$comments.id", '=', 'polls.pollable_id')->whereIn("$comments.$key", $ids), "$comments.$key", 'poll_votes.id'),
            ...$also,
        ];

        $stamps = [];
        foreach ($posts as $post) {
            $stamps["/$path/{$post->getKey()}"] = $this->stamp((string) json_encode($post->getAttributes()), ...array_map(fn (array $part): string => $part[$post->getKey()] ?? '', $parts));
        }

        return $stamps;
    }

    /**
     * @param  Collection<int, covariant Diary|GroupTopic|GroupEvent>  $posts
     * @return array<int, string>
     */
    private function images(Collection $posts): array
    {
        $images = $posts->firstOrFail()->images();

        return $this->tally($images->getRelated()->newQuery()->whereIn($images->getForeignKeyName(), $posts->modelKeys())->toBase(), $images->getForeignKeyName());
    }

    /**
     * How many there are and the newest: one added raises the second, one taken away lowers the first.
     *
     * @return array<int, string>
     */
    private function tally(QueryBuilder $rows, string $of, string $newest = 'id'): array
    {
        return $rows->groupBy($of)->selectRaw("$of as tally_of, count(*) as tally_count, max($newest) as tally_newest")->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->tally_of => $row->tally_count.'/'.$row->tally_newest])->all();
    }

    /**
     * @param  Collection<int, Group>  $groups
     * @return array<string, string>
     */
    private function groups(Member $viewer, Collection $groups): array
    {
        $ids = $groups->modelKeys();
        $parts = [
            $this->tally(DB::table('group_members')->whereIn('group_id', $ids), 'group_id'),
            $this->tally(DB::table('group_members')->whereIn('group_id', $ids)->where('member_id', $viewer->getKey()), 'group_id', 'updated_at'),
            $this->tally(DB::table('group_topics')->whereIn('group_id', $ids), 'group_id', 'bumped_at'),
            $this->tally(DB::table('group_events')->whereIn('group_id', $ids), 'group_id', 'bumped_at'),
            $this->tally(DB::table('group_topics')->whereIn('group_id', $ids), 'group_id', 'updated_at'),
            $this->tally(DB::table('group_events')->whereIn('group_id', $ids), 'group_id', 'updated_at'),
            $this->tally(DB::table('group_topics')->whereIn('group_id', $ids)->whereNull('member_id'), 'group_id'),
            $this->tally(DB::table('group_events')->whereIn('group_id', $ids)->whereNull('member_id'), 'group_id'),
            ...$this->pictures($ids),
            $this->tally(DB::table('group_calendar_entries')->whereIn('group_id', $ids), 'group_id', 'updated_at'),
        ];

        $stamps = [];
        foreach ($groups as $group) {
            $stamps["/groups/{$group->getKey()}"] = $this->stamp((string) $group->updated_at, (string) $group->getAttribute('latest_message_id'), (string) $group->getAttribute('talk_reaction_seq'), (string) $group->getAttribute('talk_read_message_id'), ...array_map(fn (array $part): string => $part[$group->getKey()] ?? '', $parts));
        }

        return $stamps;
    }

    /**
     * What a group's page shows of its latest pictures, whatever they were posted with.
     *
     * @param  list<int>  $ids
     * @return list<array<int, string>>
     */
    private function pictures(array $ids): array
    {
        return [
            $this->tally(DB::table('group_message_images as i')->join('group_messages as p', 'p.id', '=', 'i.group_message_id')->whereIn('p.group_id', $ids), 'p.group_id', 'i.id'),
            $this->tally(DB::table('group_topic_images as i')->join('group_topics as p', 'p.id', '=', 'i.post_id')->whereIn('p.group_id', $ids), 'p.group_id', 'i.id'),
            $this->tally(DB::table('group_event_images as i')->join('group_events as p', 'p.id', '=', 'i.post_id')->whereIn('p.group_id', $ids), 'p.group_id', 'i.id'),
            $this->tally(DB::table('group_topic_comment_images as i')->join('group_topic_comments as c', 'c.id', '=', 'i.post_id')->join('group_topics as p', 'p.id', '=', 'c.group_topic_id')->whereIn('p.group_id', $ids), 'p.group_id', 'i.id'),
            $this->tally(DB::table('group_event_comment_images as i')->join('group_event_comments as c', 'c.id', '=', 'i.post_id')->join('group_events as p', 'p.id', '=', 'c.group_event_id')->whereIn('p.group_id', $ids), 'p.group_id', 'i.id'),
        ];
    }

    /** @return array<string, string> the latest conversations, by what the viewer still has of each */
    private function conversations(Member $viewer): array
    {
        $received = $this->tally(DB::table('direct_message_recipients as r')->join('direct_messages as m', 'm.id', '=', 'r.direct_message_id')->whereNotNull('m.sender_id')->where('m.is_draft', false)
            ->where('r.recipient_id', $viewer->getKey())->whereNull('r.recipient_deleted_at')->whereNull('r.recipient_purged_at'), 'm.sender_id', 'm.id');
        $read = $this->tally(DB::table('direct_message_recipients as r')->join('direct_messages as m', 'm.id', '=', 'r.direct_message_id')->whereNotNull('m.sender_id')
            ->where('r.recipient_id', $viewer->getKey())->whereNotNull('r.read_at'), 'm.sender_id', 'm.id');
        $sent = $this->tally(DB::table('direct_message_recipients as r')->join('direct_messages as m', 'm.id', '=', 'r.direct_message_id')->whereNotNull('r.recipient_id')->where('m.is_draft', false)
            ->where('m.sender_id', $viewer->getKey())->whereNull('m.sender_deleted_at')->whereNull('m.sender_purged_at'), 'r.recipient_id', 'm.id');

        $newest = [];
        foreach ([$received, $sent] as $side) {
            foreach ($side as $id => $tally) {
                $newest[$id] = max($newest[$id] ?? 0, (int) explode('/', $tally)[1]);
            }
        }
        arsort($newest);

        $stamps = [];
        foreach (array_keys(array_slice($newest, 0, self::EACH, true)) as $id) {
            $stamps["/messages/$id"] = $this->stamp($received[$id] ?? '', $read[$id] ?? '', $sent[$id] ?? '');
        }

        return $stamps;
    }

    private function stamp(string ...$parts): string
    {
        return substr(hash('xxh128', implode('|', $parts)), 0, 16);
    }
}
