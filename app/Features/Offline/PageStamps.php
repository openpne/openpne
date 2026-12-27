<?php

declare(strict_types=1);

namespace App\Features\Offline;

use App\Casts\CivilDate;
use App\Features\Diary\DiaryVisibilityScope;
use App\Features\Diary\Queries\ListRecentDiaries;
use App\Features\Group\GroupRole;
use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Features\GroupTalk\Queries\JoinedTalkRooms;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Home\Data\HomeIssueDay;
use App\Features\Home\Queries\RecentPosts;
use App\Features\Home\Serializers\HomeIssueSerializer;
use App\Features\Home\UnreadCounts;
use App\Features\Notifications\NotificationTarget;
use App\Features\Notifications\NotificationTargetType;
use App\Features\Timeline\Queries\HomeFeed;
use App\Features\Timeline\TimelineFeedScope;
use App\Models\Diary;
use App\Models\Group;
use App\Models\HomeIssue;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Services\SnsSettingService;
use App\Support\Feature;
use App\Support\ModernHome;
use App\Support\SnsSettingKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * For the pages a device keeps, a short text that changes when the page does, so that it reads again only what changed.
 *
 * Two questions, asked apart. Who may read what, and what stands in a list, is asked of the rows as they are now, by the
 * rules the pages use: whatever closed a post to the viewer, it is missing here, and nothing says why. What changed
 * inside a post is {@see PageNumbers}.
 *
 * It need not see everything: a page is read again within a day whatever its stamp says (sw-offline.js), which is when a
 * new name or face of an author arrives. It must see what someone took away. A page the viewer may no longer open has no
 * stamp here and the device asks for it, to be refused.
 */
final class PageStamps
{
    private const int EACH = 20;

    private string $salt = '';

    private const array ALIASES = [PageNumbers::DIARY => 'diary', PageNumbers::TIMELINE => 'timelinePost', PageNumbers::TOPIC => 'groupTopic', PageNumbers::EVENT => 'groupEvent'];

    public function __construct(private readonly ListRecentDiaries $diaries, private readonly HomeFeed $timeline, private readonly JoinedTalkRooms $rooms, private readonly PageNumbers $numbers, private readonly UnreadCounts $unread, private readonly RecentPosts $recent, private readonly SnsSettingService $settings) {}

    /**
     * @param  list<string>  $named  addresses the device asks about beside the latest
     * @return array{pages: object, rooms: object} stamps by address, and of the talks by group
     */
    public function __invoke(Member $viewer, array $named): array
    {
        $me = (int) $viewer->getKey();
        // What the site offers, and its own stickers, stand on every page.
        $this->salt = hash('xxh128', DB::table('sns_settings')->orderBy('key')->get()->toJson().json_encode($this->tally(DB::table('stickers')->whereNull('group_id'), 'is_enabled', 'updated_at')));
        $latest = DB::table('home_issues')->max('id');
        $issues = $this->issues($named);
        $stories = DB::table('home_issue_items')->whereIn('home_issue_id', [$latest, ...$issues])->orderBy('home_issue_id')->orderBy('id')->get(['home_issue_id', 'section', 'rank', 'source_type', 'source_id', 'stats']);

        $groups = Feature::Group->enabled() ? $this->rooms->ordered($viewer)->limit(self::EACH)->get() : new Collection;
        $mine = $groups->count() < self::EACH ? $groups->modelKeys() : DB::table('group_members')->where('member_id', $me)->pluck('group_id')->all();

        $listed = [
            PageNumbers::DIARY => Feature::Diary->enabled() ? ($this->diaries)($viewer, null, self::EACH)->rows->modelKeys() : [],
            PageNumbers::TIMELINE => Feature::Timeline->enabled() ? $this->timeline->summaries($viewer, self::EACH)->modelKeys() : [],
            PageNumbers::TOPIC => Feature::GroupTopic->enabled() ? $this->latest('group_topics', $mine) : [],
            PageNumbers::EVENT => Feature::GroupEvent->enabled() ? $this->latest('group_events', $mine) : [],
        ];
        $asked = [];
        foreach ([PageNumbers::DIARY => 'diary', PageNumbers::TIMELINE => 'timeline', PageNumbers::TOPIC => 'topics', PageNumbers::EVENT => 'events'] as $kind => $path) {
            $of = $stories->where('source_type', self::ALIASES[$kind])->pluck('source_id')->all();
            $asked[$kind] = array_values(array_unique([...$listed[$kind], ...$this->ids($named, $path), ...$of]));
        }
        $wanted = $asked;
        $said = $this->said($groups->modelKeys());
        [$cites, $cited, $elsewhere] = $this->cites($asked, $said->pluck('id')->all(), $viewer);
        foreach ($cited as $kind => $ids) {
            $asked[$kind] = array_values(array_unique([...$asked[$kind], ...$ids]));
        }
        $asked = array_map(fn (string $kind): array => $this->enabled($kind) ? $asked[$kind] : [], array_combine(array_keys($asked), array_keys($asked)));
        $diaries = $asked[PageNumbers::DIARY] === [] ? new Collection : $this->readable($viewer)->whereIn('id', $asked[PageNumbers::DIARY])->get(['id', 'member_id', 'visibility']);
        $things = [
            PageNumbers::DIARY => $diaries->modelKeys(),
            PageNumbers::TIMELINE => $this->threads($viewer, $asked[PageNumbers::TIMELINE]),
            PageNumbers::TOPIC => $this->within('group_topics', $asked[PageNumbers::TOPIC], $me),
            PageNumbers::EVENT => $this->within('group_events', $asked[PageNumbers::EVENT], $me),
            PageNumbers::GROUP => $groups->modelKeys(),
        ];
        $numbers = $this->numbers->of($things);
        $boards = [];
        foreach ([PageNumbers::TOPIC => 'group_topics', PageNumbers::EVENT => 'group_events'] as $kind => $table) {
            $boards[$kind] = $things[$kind] === [] ? [] : DB::table($table)->whereIn('id', $things[$kind])->pluck('group_id', 'id')->all();
        }
        $heads = $this->heads([...$groups->modelKeys(), ...array_merge(...array_values($boards))], $me);
        // The page of a topic or an event heads with the group.
        $of = array_map(fn (array $board): array => array_map(fn (int $group): string => $heads[$group], $board), $boards);
        // A diary names the ones before and after it.
        $authors = $diaries->isEmpty() ? [] : $this->tally($this->readable($viewer)->whereIn('diaries.member_id', $diaries->pluck('member_id')->unique()->all())->toBase(), 'diaries.member_id', 'diaries.updated_at');

        $today = now()->toDateString();
        $own = [];
        foreach ($diaries as $diary) {
            $own[PageNumbers::DIARY][$diary->id] = [(string) $diary->visibility->value, $authors[$diary->member_id] ?? '', $numbers[PageNumbers::DIARY][$diary->id] ?? ''];
        }
        foreach ([PageNumbers::TIMELINE, PageNumbers::TOPIC, PageNumbers::EVENT] as $kind) {
            foreach ($things[$kind] as $id) {
                // An event closes by the day.
                $own[$kind][$id] = [$numbers[$kind][$id] ?? '', $of[$kind][$id] ?? '', $kind === PageNumbers::EVENT ? $today : ''];
            }
        }
        // A post shows a card of the one it links to, by what the reader may see of that one now.
        $through = fn (string $from): array => array_map(fn (array $to): string => implode(' ', $to).' '.json_encode($own[$to[0]][$to[1]] ?? null), $cites[$from] ?? []);
        $pages = [];
        foreach ([PageNumbers::DIARY => 'diary', PageNumbers::TIMELINE => 'timeline', PageNumbers::TOPIC => 'topics', PageNumbers::EVENT => 'events'] as $kind => $path) {
            foreach ($own[$kind] ?? [] as $id => $parts) {
                if (in_array($id, $wanted[$kind], true)) {
                    $pages["/$path/$id"] = $this->stamp(...$parts, ...$through("$kind $id"));
                }
            }
        }
        $kinds = array_flip(self::ALIASES);
        // The other sources are told by their own rows, which are gone with a member who left or a talk message taken back.
        foreach (['member' => 'members', 'group' => 'groups', 'groupMessage' => 'group_messages'] as $alias => $table) {
            $kinds[$alias] = $alias;
            $own[$alias] = $this->tally(DB::table($table)->whereIn('id', $stories->where('source_type', $alias)->pluck('source_id')->all()), 'id', $alias === 'groupMessage' ? 'updated_at' : 'id');
        }
        $told = fn (?int $issue): string => $stories->where('home_issue_id', $issue)->map(fn (object $story): string => json_encode([$story, $own[$kinds[$story->source_type] ?? ''][$story->source_id] ?? null]))->implode('');
        foreach ($issues as $address => $issue) {
            // The way to the next day appears at the foot of the last one.
            $pages[$address] = $this->stamp($told($issue), $issue >= $latest - 1 ? (string) $latest : '');
        }
        $rooms = [];
        foreach ($groups as $group) {
            $talk = array_map(fn (string $name): string => (string) $group->getAttribute($name), ['latest_message_id', 'talk_reaction_seq', 'talk_read_message_id', 'talk_notify_level']);
            $pages["/groups/{$group->getKey()}"] = $this->stamp($today, $heads[$group->getKey()], $numbers[PageNumbers::GROUP][$group->getKey()] ?? '', ...$talk);
        }
        // One whose author has left stays, without a name. An answer shows the message it answers, however old that one is.
        $answered = DB::table('group_messages')->whereIn('id', $said->pluck('in_reply_to_id')->filter()->unique()->values()->all())->pluck('member_id', 'id')->all();
        $name = fn (?int $id, ?int $member): string => $id.($member === null ? '-' : '');
        $said = $said->groupBy('group_id')->map(fn (iterable $of): string => collect($of)->map(fn (object $one): string => $name($one->id, $one->member_id)
            .(array_key_exists((int) $one->in_reply_to_id, $answered) ? '<'.$name($one->in_reply_to_id, $answered[$one->in_reply_to_id]) : ''))->implode(','))->all();
        foreach (Feature::GroupTalk->enabled() ? $groups : [] as $group) {
            $rooms[(int) $group->getKey()] = $this->stamp($pages["/groups/{$group->getKey()}"], $said[$group->getKey()] ?? '', ...$through('room '.$group->getKey()));
        }
        $talks = Feature::DirectMessage->enabled() ? $this->conversations($viewer) : [];
        $pages += $talks;

        $list = fn (string $path, array $ids): string => $this->stamp(...array_map(fn (int $id): string => $id.($pages["/$path/$id"] ?? ''), $ids));
        $friends = DB::table('friendships')->where('member_id', $me)->orderBy('friend_id')->pluck('friend_id')->implode(',');
        $dates = $this->tally(DB::table('group_events')->whereIn('group_id', $mine), 'group_id', 'updated_at');
        $entries = $this->tally(DB::table('group_calendar_entries')->whereIn('group_id', $mine), 'group_id', 'updated_at');
        $mineOnly = $this->tally(DB::table('group_calendar_entries')->where('owner_id', $me), 'owner_id', 'updated_at');
        $notices = DB::table('notifications')->where('notifiable_type', $viewer->getMorphClass())->where('notifiable_id', $me);
        $drafts = $this->tally(DB::table('direct_messages')->where('sender_id', $me)->where('is_draft', true), 'sender_id', 'updated_at');

        $lists = array_filter([
            '/notifications' => $this->stamp(...array_values($this->tally(clone $notices, 'notifiable_id', 'created_at')), ...['read'], ...array_values($this->tally($notices->whereNotNull('read_at'), 'notifiable_id', 'read_at')), ...$through('notices'), ...[json_encode([$talks, $elsewhere])]),
            '/friend/list' => Feature::Friend->enabled() ? $this->stamp($friends) : null,
            '/diary/list' => Feature::Diary->enabled() ? $list('diary', $listed[PageNumbers::DIARY]) : null,
            '/groups/mine' => Feature::Group->enabled() ? $this->stamp(implode(',', $mine), ...array_values($rooms)) : null,
            '/timeline' => Feature::Timeline->enabled() ? $list('timeline', $listed[PageNumbers::TIMELINE]) : null,
            '/topics' => Feature::GroupTopic->enabled() ? $list('topics', $listed[PageNumbers::TOPIC]) : null,
            '/events' => Feature::GroupEvent->enabled() ? $list('events', $listed[PageNumbers::EVENT]) : null,
            '/calendar' => Feature::GroupCalendar->enabled() ? $this->stamp($today, implode(',', $mine), json_encode([$dates, $entries, $mineOnly]), $list('events', $listed[PageNumbers::EVENT])) : null,
            '/messages' => Feature::DirectMessage->enabled() ? $this->stamp(json_encode([$talks, $drafts])) : null,
        ], fn (?string $stamp): bool => $stamp !== null);
        $lists["/member/$me"] = $this->stamp((string) $viewer->updated_at, json_encode([
            $this->tally(DB::table('member_profiles')->where('member_id', $me), 'member_id', 'updated_at'),
            $this->tally(DB::table('member_images')->where('member_id', $me), 'member_id'),
            $this->tally(DB::table('member_covers')->where('member_id', $me), 'member_id'),
            $this->tally(DB::table('diaries')->where('member_id', $me), 'member_id', 'updated_at'),
            $this->tally(DB::table('timeline_posts')->where('member_id', $me), 'member_id', 'updated_at'),
        ]), $lists['/friend/list'] ?? '', $lists['/timeline'] ?? '', $lists['/groups/mine'] ?? '');
        // Whoever opens the home first after 06:00 publishes the next issue, so the hour alone is a change.
        $due = HomeIssueDay::latest(CarbonImmutable::now())->toDateString();
        $front = match (true) {
            // Of the digests on this home not all are looked at here, so it is read each time.
            $this->settings->get(SnsSettingKey::ModernHome) === ModernHome::WhatsNew => (string) hrtime(true),
            $latest === null => json_encode(HomeIssueSerializer::posts(($this->recent)($viewer, CarbonImmutable::now()))),
            default => $told($latest),
        };
        $lists['/'] = $this->stamp($today, $due, (string) $latest, $front, json_encode($this->unread->for($viewer)), ...array_values($lists));

        return ['pages' => (object) [...$lists, ...$pages], 'rooms' => (object) $rooms];
    }

    /**
     * @param  list<string>  $named
     * @return array<string, int> the issues among them, by address
     */
    private function issues(array $named): array
    {
        $days = [];
        foreach ($named as $address) {
            if (preg_match('#\A/home/(\d{4})/(\d{1,2})/(\d{1,2})\z#', $address, $found) === 1) {
                if (checkdate((int) $found[2], (int) $found[3], (int) $found[1])) {
                    $days[sprintf('%04d-%02d-%02d', (int) $found[1], (int) $found[2], (int) $found[3])] = $address;
                }
            }
        }
        if ($days === []) {
            return [];
        }

        return HomeIssue::query()->whereIn('issue_date', array_map(fn (string $day): string => CivilDate::format(CarbonImmutable::parse($day)), array_keys($days)))->get(['id', 'issue_date'])
            ->mapWithKeys(fn (HomeIssue $issue): array => [$days[$issue->issue_date->format('Y-m-d')] => (int) $issue->getKey()])->all();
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

    /** @return Builder<Diary> */
    private function readable(Member $viewer): Builder
    {
        return Diary::query()->where(fn (Builder $query) => DiaryVisibilityScope::applyReadable($query, $viewer));
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function threads(Member $viewer, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $posts = TimelinePost::query()->whereNull('in_reply_to_id')->whereIn('timeline_posts.id', $ids);
        TimelineFeedScope::apply($posts, $viewer);

        return $posts->pluck('id')->all();
    }

    private function enabled(string $kind): bool
    {
        $feature = match ($kind) {
            PageNumbers::DIARY => Feature::Diary,
            PageNumbers::TIMELINE => Feature::Timeline,
            PageNumbers::TOPIC => Feature::GroupTopic,
            PageNumbers::EVENT => Feature::GroupEvent,
        };

        return $feature->enabled();
    }

    /**
     * The messages a talk opens with, and one more: that there are older ones is shown too. Never all of a talk, which
     * may have been going on for years.
     *
     * @param  list<int>  $groups
     * @return SupportCollection<int, object{id: int, group_id: int, member_id: int|null, in_reply_to_id: int|null}>
     */
    private function said(array $groups): SupportCollection
    {
        $all = null;
        foreach (array_unique($groups) as $group) {
            $newest = DB::query()->fromSub(DB::table('group_messages')->where('group_id', $group)->orderByDesc('created_at')->orderByDesc('id')->limit(GroupTalkMessages::PER_PAGE + 1)->select(['id', 'group_id', 'member_id', 'in_reply_to_id']), 'one');
            $all = $all === null ? $newest : $all->unionAll($newest);
        }

        return $all?->get() ?? collect();
    }

    /**
     * Which posts show something of which others: by the card of a link to a page of this site, and the newest notices by their excerpt.
     *
     * @param  array<string, list<int>>  $from
     * @param  list<int>  $said  messages of the talks
     * @return array{array<string, list<array{string, int}>>, array<string, list<int>>, string} and what else the notices show, as it is now
     */
    private function cites(array $from, array $said, Member $viewer): array
    {
        $card = fn (string $kind, string $table, string $of): QueryBuilder => DB::table("$table as p")->join('link_cards as c', 'c.id', '=', 'p.link_card_id')
            ->whereNotNull('c.internal_context')->whereIn($kind === 'room' ? 'p.id' : "p.$of", $from[$kind] ?? $said)->selectRaw('? as kind', [$kind])->addSelect(["p.$of as id", 'c.internal_context as context', 'c.internal_record_id as record']);
        $all = $card('room', 'group_messages', 'group_id')
            ->unionAll($card(PageNumbers::DIARY, 'diaries', 'id'))->unionAll($card(PageNumbers::DIARY, 'diary_comments', 'diary_id'))->unionAll($card(PageNumbers::DIARY, 'body_link_cards', 'diary_id'))
            ->unionAll($card(PageNumbers::TOPIC, 'group_topics', 'id'))->unionAll($card(PageNumbers::TOPIC, 'group_topic_comments', 'group_topic_id'))->unionAll($card(PageNumbers::TOPIC, 'body_link_cards', 'group_topic_id'))
            ->unionAll($card(PageNumbers::EVENT, 'group_events', 'id'))->unionAll($card(PageNumbers::EVENT, 'group_event_comments', 'group_event_id'))->unionAll($card(PageNumbers::EVENT, 'body_link_cards', 'group_event_id'))
            ->unionAll($card(PageNumbers::TIMELINE, 'timeline_posts', 'id'))->unionAll($card(PageNumbers::TIMELINE, 'timeline_posts', 'in_reply_to_id'))
            ->get();
        $kinds = ['diary' => PageNumbers::DIARY, 'topic' => PageNumbers::TOPIC, 'event' => PageNumbers::EVENT, 'timeline' => PageNumbers::TIMELINE];

        $cites = $cited = [];
        $messages = $rooms = $named = [];
        $cite = function (string $by, string $kind, int $id) use (&$cites, &$cited): void {
            $cites[$by][] = [$kind, $id];
            $cited[$kind][] = $id;
        };
        foreach ($all as $row) {
            if (isset($kinds[$row->context])) {
                $cite("$row->kind $row->id", $kinds[$row->context], (int) $row->record);
            }
        }
        // More than the list shows: some kinds are not shown to everyone.
        foreach ($viewer->notifications()->limit(3 * self::EACH)->get() as $notice) {
            $target = NotificationTarget::of($notice);
            $kind = match ($target?->type) {
                NotificationTargetType::Diary => PageNumbers::DIARY,
                NotificationTargetType::Topic => PageNumbers::TOPIC,
                NotificationTargetType::Event => PageNumbers::EVENT,
                NotificationTargetType::TimelinePost => PageNumbers::TIMELINE,
                default => null,
            };
            if ($kind !== null) {
                $cite('notices', $kind, $target->id);
            }
            $named[] = (int) ($notice->data['group_id'] ?? 0);
            if ($target?->type === NotificationTargetType::TalkMessage) {
                $messages[] = $target->id;
            } elseif ($target?->type === NotificationTargetType::TalkRoom) {
                $rooms[] = $target->id;
            }
        }
        // A notice names the group of what it tells of, also to one who has left it since.
        $of = fn (string $table, string $kind): array => DB::table($table)->whereIn('id', array_column(array_filter($cites['notices'] ?? [], fn (array $to): bool => $to[0] === $kind), 1))->pluck('group_id')->all();
        $told = json_encode([
            DB::table('groups')->whereIn('id', [...$named, ...$of('group_topics', PageNumbers::TOPIC), ...$of('group_events', PageNumbers::EVENT)])->orderBy('id')->pluck('name', 'id'),
            DB::table('group_messages')->whereIn('id', $messages)->orderBy('id')->get(['id', 'member_id', 'updated_at', 'edited_at']),
            $this->said($rooms)->pluck('id'), DB::table('groups')->whereIn('id', $rooms)->pluck('talk_reaction_seq', 'id'),
        ]);

        return [$cites, $cited, $told];
    }

    /**
     * What every page of a group says of it. Not the time of its last change: that would tell its members of a handover
     * the administrator has only offered to somebody.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function heads(array $ids, int $me): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $people = $this->tally(DB::table('group_members')->whereIn('group_id', $ids), 'group_id');
        $running = DB::table('group_members')->whereIn('group_id', $ids)->where('role', '!=', GroupRole::Member->value)->orderBy('id')->get(['group_id', 'member_id', 'role'])->groupBy('group_id');
        $stickers = $this->tally(DB::table('stickers')->whereIn('group_id', $ids), 'group_id', 'updated_at');

        return DB::table('groups')->whereIn('id', $ids)->get()->mapWithKeys(function (object $group) use ($me, $people, $running, $stickers): array {
            $of = $running[$group->id] ?? collect();
            $told = (int) $group->pending_admin_member_id === $me || $of->contains('member_id', $me) ? [] : ['pending_admin_member_id', 'pending_admin_note', 'is_join_notification_enabled'];
            $shown = array_diff_key((array) $group, array_flip(['updated_at', 'talk_reaction_seq', ...$told]));

            return [(int) $group->id => json_encode([$shown, $people[$group->id] ?? null, $of, $stickers[$group->id] ?? null])];
        })->all();
    }

    /**
     * On the boards of the viewer's groups and those open to all members, as GroupTopicAccess lets them in.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function within(string $table, array $ids, int $me): array
    {
        return $ids === [] ? [] : DB::table($table)->join('groups', 'groups.id', '=', "$table.group_id")->whereIn("$table.id", $ids)
            ->where(fn (QueryBuilder $open) => $open->where('groups.topic_read_access', TopicReadAccess::Everyone->value)
                ->orWhereIn('groups.id', DB::table('group_members')->where('member_id', $me)->select('group_id')))->pluck("$table.id")->all();
    }

    /**
     * @param  list<int>  $groups
     * @return list<int>
     */
    private function latest(string $table, array $groups): array
    {
        return $groups === [] ? [] : DB::table($table)->whereIn('group_id', $groups)->orderByDesc('bumped_at')->orderByDesc('id')->limit(self::EACH)->pluck('id')->all();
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

    /** @return array<int, string> how many there are and the newest ({@see PageNumbers}) */
    private function tally(QueryBuilder $rows, string $of, string $newest = 'id'): array
    {
        return PageNumbers::tally($rows, $of, $newest);
    }

    /** With the site's key: a number that counts for the whole site would tell how much is written out of sight. */
    private function stamp(string ...$parts): string
    {
        return substr(hash_hmac('sha256', $this->salt.json_encode($parts, JSON_THROW_ON_ERROR), (string) config('app.key')), 0, 16);
    }
}
