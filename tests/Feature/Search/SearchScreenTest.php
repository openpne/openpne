<?php

namespace Tests\Feature\Search;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Search\Queries\FoundElsewhere;
use App\Features\Search\Queries\SearchEntries;
use App\Features\Search\SearchKind;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use App\Support\Stream\StreamCursor;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SearchScreenTest extends TestCase
{
    use RefreshDatabase;

    private Member $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->viewer = Member::factory()->create();
    }

    public function test_the_entrance_leads_to_the_first_kind_the_site_offers(): void
    {
        $this->actingAs($this->viewer)->get('/search')->assertRedirect('/search/diary');

        $this->setSnsSetting(SnsSettingKey::DiarySearchEnabled, false);
        $this->get('/search')->assertRedirect('/search/timeline');

        $this->setSnsSetting(SnsSettingKey::FeatureTimelineEnabled, false);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $this->get('/search')->assertRedirect('/search/message');

        $this->setSnsSetting(SnsSettingKey::FeatureDirectMessageEnabled, false);
        $this->get('/search')->assertRedirect('/member/search');
    }

    public function test_the_openpne3_forward_is_unchanged(): void
    {
        $this->actingAs($this->viewer);

        $this->get('/search?search_module=member&search_query=rin')->assertRedirect('/member/search?name=rin');
        $this->get('/search?search_module=community&search_query=tea')->assertRedirect('/groups?search_query=tea');
        $this->get('/search?search_module=other')->assertNotFound();
        $this->get('/search?search_module=')->assertNotFound();
        $this->get('/search?search_query=tea')->assertNotFound();
    }

    public function test_a_classic_reader_is_sent_to_the_search_that_surface_has(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $this->actingAs($this->viewer);

        $this->get('/search')->assertRedirect('/member/search');
        $this->get('/search/diary?keyword=tea')->assertRedirect('/diary/search?keyword=tea');
        $this->get('/search/topic?keyword=tea')->assertRedirect('/communityTopic/search?keyword=tea');
        $this->get('/search/event?keyword=tea')->assertRedirect('/communityEvent/search?keyword=tea');
        $this->get('/search/group?keyword=tea')->assertRedirect('/groups?keyword=tea');
        $this->get('/search/timeline?keyword=tea')->assertRedirect('/timeline');
        $this->get('/search/talk?keyword=tea')->assertRedirect('/groups/mine');
        $this->get('/search/calendar?keyword=tea')->assertRedirect('/groups/mine');
        $this->get('/search/message?keyword=tea')->assertRedirect('/message');
    }

    public function test_a_guest_is_sent_to_log_in(): void
    {
        $this->get('/search/diary?keyword=tea')->assertRedirect('/login');
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return array_combine($values = array_column(SearchKind::cases(), 'value'), array_map(fn (string $value): array => [$value], $values));
    }

    #[DataProvider('kinds')]
    public function test_each_kind_lists_its_own_matches_alone(string $kind): void
    {
        $group = Group::factory()->create(['name' => 'Green tea club', 'topic_read_access' => TopicReadAccess::Everyone]);
        Group::factory()->create(['name' => 'Coffee club']);
        $this->join($group);
        $ids = [
            'diary' => Diary::factory()->create(['title' => 'Note', 'body' => 'some green TEA', 'visibility' => Visibility::Members])->getKey(),
            'timeline' => TimelinePost::factory()->create(['body' => 'tea, then green', 'visibility' => Visibility::Members])->getKey(),
            'topic' => GroupTopic::factory()->for($group)->create(['name' => 'Green tea', 'body' => 'x'])->getKey(),
            'event' => GroupEvent::factory()->for($group)->create(['name' => 'Party', 'body' => 'green tea'])->getKey(),
            'calendar' => $this->planned($group, ['title' => 'Party', 'place' => 'Green room', 'note' => 'bring tea'])->getKey(),
            'group' => $group->getKey(),
            'talk' => $this->talk($group, 'Green tea?')->getKey(),
            'message' => $this->received('a tea of green')->getKey(),
        ];
        $this->planned($group, ['title' => 'black tea']);
        $this->talk($group, 'black tea');
        $this->received('black tea');
        Diary::factory()->create(['title' => 'tea', 'body' => 'black', 'visibility' => Visibility::Members]);
        TimelinePost::factory()->create(['body' => 'black tea', 'visibility' => Visibility::Members]);
        GroupTopic::factory()->for($group)->create(['name' => 'Black tea', 'body' => 'x']);
        GroupEvent::factory()->for($group)->create(['name' => 'Black tea', 'body' => 'x']);

        $this->search($kind, 'green　tea')
            ->assertInertia(fn ($page) => $page->component('search/index')
                ->where('kind', $kind)
                ->where('searchKinds', ['diary', 'timeline', 'topic', 'event', 'calendar', 'group', 'talk', 'message'])
                ->has('entries.data', 1)
                ->where('entries.data.0.id', $ids[$kind])
                ->where('entries.searchedTo', null));
    }

    /** @param  array<string, mixed>  $with */
    private function planned(Group $group, array $with): GroupCalendarEntry
    {
        return GroupCalendarEntry::factory()->for($group)->create(['place' => null, 'note' => null, ...$with]);
    }

    /** @return array<string, string> the day each title found is opened on, in the order listed */
    private function daysFound(string $query = ''): array
    {
        $days = [];
        $this->get("/search/calendar?keyword=tea{$query}")->assertInertia(function ($page) use (&$days): void {
            $days = array_column($page->toArray()['props']['entries']['data'], 'day', 'title');
        });

        return $days;
    }

    public function test_calendar_entries_of_the_readers_own_groups_come_by_their_day_and_open_on_the_next_one(): void
    {
        $this->travelTo('2027-06-16 09:00:00');
        $group = Group::factory()->create();
        $this->join($group);
        $on = fn (string $title, string $day, array $more = []) => $this->planned($group, ['title' => $title, 'start_date' => $day, 'end_date' => $day, 'start_time' => null, ...$more]);
        $on('tea weekly', '2026-01-07', ['repeats' => 'week', 'skipped_days' => ['2027-06-16']]);
        $on('tea ended', '2026-01-08', ['repeats' => 'week', 'repeats_until' => '2026-02-05', 'skipped_days' => ['2026-02-05']]);
        $on('tea yearly', '2020-06-15', ['repeats' => 'year']);
        $on('tea camp', '2027-05-15', ['end_date' => '2027-05-18', 'repeats' => 'month_day', 'start_time' => '10:00']);
        $on('tea later', '2027-12-01');
        $on('tea before', '2026-12-01');
        $on('coffee', '2027-06-20');
        $this->planned(Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]), ['title' => 'tea of others']);

        $this->actingAs($this->viewer);
        $this->assertSame([
            'tea later' => '2027-12-01',
            'tea camp' => '2027-06-15', 'tea yearly' => '2028-06-15', 'tea weekly' => '2027-06-23',
            'tea before' => '2026-12-01', 'tea ended' => '2026-01-29',
        ], $this->daysFound());
    }

    public function test_calendar_entries_are_read_on_page_by_page_and_by_windows(): void
    {
        $this->travelTo('2027-01-04 09:00:00');
        $group = Group::factory()->create();
        $this->join($group);
        $goesOn = array_map(fn (): int => (int) $this->planned($group, ['title' => 'tea', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01', 'repeats' => 'week'])->getKey(), range(1, 5));
        // Three a day, so that a page and a window end within one.
        foreach (range(0, 24) as $n) {
            $this->planned($group, ['title' => "tea {$n}", 'start_date' => $day = CarbonImmutable::parse('2027-01-01')->addDays(intdiv($n, 3)), 'end_date' => $day]);
        }
        $all = GroupCalendarEntry::query()->whereNull('repeats')->orderByDesc('start_date')->orderByDesc('id')->pluck('id')->all();
        array_splice($all, 25 - 9 - 3 + 3, 0, array_reverse($goesOn)); // Under those of today, which were added later.
        $search = app(SearchEntries::class);

        foreach ([[1000, 7], [7, 20], [4, 3]] as [$window, $perPage]) {
            $ids = [];
            $before = null;
            do {
                $page = $search($this->viewer, SearchKind::Calendar, ['tea'], $before === null ? null : StreamCursor::tryParse((string) $before), $window, $perPage);
                $ids = [...$ids, ...$page->rows->modelKeys()];
                $before = $page->next;
            } while ($before !== null);
            $this->assertSame($all, array_map(intval(...), $ids), "window {$window}, page {$perPage}");
        }
        $this->assertSame('2027-01-08', $search($this->viewer, SearchKind::Calendar, ['coffee'], null, 4)->searchedTo?->toDateString());
    }

    public function test_a_member_search_that_finds_nobody_names_the_tabs_too(): void
    {
        $group = Group::factory()->create();
        $this->join($group);
        $this->talk($group, 'black tea');
        $this->actingAs($this->viewer);
        $foundIn = fn (string $name): array => $this->get('/member/search?'.http_build_query(['name' => $name]))->assertOk()->inertiaProps('foundIn');

        $this->assertSame(['talk'], $foundIn('black tea'));
        $this->assertSame([], $foundIn(''));
        $this->assertSame([], $foundIn(implode(' ', range('a', 'k'))));
        Member::factory()->create(['name' => 'black tea']);
        $this->assertSame([], $foundIn('black tea'));
    }

    public function test_a_search_that_finds_nothing_names_the_tabs_that_do(): void
    {
        $group = Group::factory()->create(['name' => 'Cyclists']);
        $this->join($group);
        $elsewhere = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->talk($elsewhere, 'tea');
        GroupTopic::factory()->for($elsewhere)->create(['name' => 'tea', 'body' => 'x']);
        Diary::factory()->create(['title' => 'tea', 'visibility' => Visibility::Private]);
        $foundIn = fn (string $kind, string $more = ''): array => $this->search($kind, 'tea'.$more)->inertiaProps('foundIn');

        $this->assertSame([], $foundIn('diary'));
        $this->planned($group, ['title' => 'tea']);
        GroupTopic::factory()->for($group)->create(['name' => 'tea', 'body' => 'x']);
        $this->talk($group, 'tea');
        Member::factory()->create(['name' => 'Teal']);
        $this->assertSame(['talk', 'topic', 'calendar', 'member'], $foundIn('diary'));
        $this->assertSame([], $foundIn('talk'), 'Something was found.');
        $this->assertSame([], $this->get('/search/diary?keyword=')->inertiaProps('foundIn'));

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->assertSame(['topic', 'calendar', 'member'], $foundIn('diary'));
        $this->assertSame([], app(FoundElsewhere::class)($this->viewer, ['tea'], [SearchKind::Topic], seconds: 0.0));
    }

    #[DataProvider('kinds')]
    public function test_a_blank_keyword_lists_nothing(string $kind): void
    {
        Group::factory()->create();
        Diary::factory()->create(['visibility' => Visibility::Members]);

        $this->search($kind, '　 ')->assertInertia(fn ($page) => $page->where('hasKeyword', false)->has('entries.data', 0));
    }

    public function test_a_diary_beyond_the_members_or_by_an_author_who_blocks_the_reader_is_not_found(): void
    {
        $blocker = Member::factory()->create();
        $this->block($blocker);
        Diary::factory()->create(['title' => 'tea', 'visibility' => Visibility::Private]);
        Diary::factory()->create(['title' => 'tea', 'visibility' => Visibility::Friends]);
        Diary::factory()->for($blocker)->create(['title' => 'tea', 'visibility' => Visibility::Members]);
        $seen = Diary::factory()->create(['title' => 'tea', 'visibility' => Visibility::Members]);

        $this->assertSame([$seen->getKey()], $this->found('diary', 'tea'));
    }

    public function test_the_timeline_is_searched_as_the_reader_reads_it(): void
    {
        [$friend, $stranger, $blocker] = Member::factory()->count(3)->create()->all();
        DB::table('friendships')->insert([
            ['member_id' => $this->viewer->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
            ['member_id' => $friend->getKey(), 'friend_id' => $this->viewer->getKey(), 'created_at' => now()],
        ]);
        $this->block($blocker);
        $post = fn (Member $author, Visibility $visibility, array $more = []): TimelinePost => TimelinePost::factory()->for($author)->create(['body' => 'tea', 'visibility' => $visibility, ...$more]);

        $seen = [
            $post($this->viewer, Visibility::Private),
            $post($friend, Visibility::Friends),
            $post($stranger, Visibility::Members),
        ];
        $post($friend, Visibility::Private);
        $post($stranger, Visibility::Friends);
        $post($blocker, Visibility::Members);
        // The thread is one press away from its first post, as in every list of posts.
        $post($stranger, Visibility::Members, ['in_reply_to_id' => $seen[2]->getKey()]);

        $this->assertEqualsCanonicalizing(array_map(fn (TimelinePost $p): int => $p->getKey(), $seen), $this->found('timeline', 'tea'));
    }

    public function test_a_closed_groups_boards_are_searched_for_its_members_alone(): void
    {
        $closed = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $topic = GroupTopic::factory()->for($closed)->create(['name' => 'tea']);
        $event = GroupEvent::factory()->for($closed)->create(['name' => 'tea']);

        $this->assertSame([], $this->found('topic', 'tea'));
        $this->assertSame([], $this->found('event', 'tea'));

        GroupMember::factory()->create(['group_id' => $closed->getKey(), 'member_id' => $this->viewer->getKey()]);

        $this->assertSame([$topic->getKey()], $this->found('topic', 'tea'));
        $this->assertSame([$event->getKey()], $this->found('event', 'tea'));
    }

    /** An open group's talk may be read by anyone, but a list of talks holds the joined ones. */
    public function test_only_the_talks_the_reader_has_joined_are_searched(): void
    {
        [$mine, $closed] = Group::factory()->count(2)->create(['topic_read_access' => TopicReadAccess::MembersOnly])->all();
        $open = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        $asked = Group::factory()->create();
        DB::table('group_join_requests')->insert(['group_id' => $asked->getKey(), 'member_id' => $this->viewer->getKey(), 'created_at' => now()]);
        foreach ([$closed, $open, $asked] as $group) {
            $this->talk($group, 'tea');
        }
        $this->assertSame([], $this->found('talk', 'tea'));

        $membership = $this->join($mine);
        $message = $this->talk($mine, 'tea');
        $this->search('talk', 'tea')->assertInertia(fn ($page) => $page
            ->has('entries.data', 1)
            ->where('entries.data.0.id', $message->getKey())
            ->where('entries.data.0.author.id', $message->member_id)
            ->where('entries.data.0.group', ['id' => $mine->getKey(), 'name' => $mine->name]));

        $membership->delete();
        $this->assertSame([], $this->found('talk', 'tea'));
    }

    /** The talk hides neither, and a message removed or edited is found as it is now. */
    public function test_the_talk_is_searched_as_it_is_read(): void
    {
        $group = Group::factory()->create();
        $this->join($group);
        $blocker = Member::factory()->create();
        $this->block($blocker);
        $byBlocker = $this->talk($group, 'tea', ['member_id' => $blocker->getKey()]);
        $byWithdrawn = $this->talk($group, 'tea', ['member_id' => null]);
        $this->talk($group, 'tea')->delete();
        $this->talk($group, 'tea')->update(['body' => 'coffee']);

        $this->assertSame([$byWithdrawn->getKey(), $byBlocker->getKey()], $this->found('talk', 'tea'));
    }

    public function test_only_the_readers_own_side_of_their_own_messages_is_searched(): void
    {
        [$friend, $other] = Member::factory()->count(2)->create()->all();
        $received = $this->message($friend, $this->viewer, 'tea');
        $sent = $this->message($this->viewer, $friend, 'tea');

        $this->message($friend, $other, 'tea');
        $this->message($friend, $this->viewer, 'tea', receipt: ['recipient_deleted_at' => now()]);
        $this->message($friend, $this->viewer, 'tea', receipt: ['recipient_deleted_at' => now(), 'recipient_purged_at' => now()]);
        $this->message($this->viewer, $friend, 'tea', ['sender_deleted_at' => now()]);
        $this->message($this->viewer, $friend, 'tea', ['sender_deleted_at' => now(), 'sender_purged_at' => now()]);
        DirectMessage::factory()->draft()->create(['sender_id' => $this->viewer->getKey(), 'draft_recipient_id' => $friend->getKey(), 'body' => 'tea']);
        DirectMessage::factory()->draft()->create(['sender_id' => $friend->getKey(), 'draft_recipient_id' => $this->viewer->getKey(), 'body' => 'tea']);
        // The other side's trash is the other side's.
        $kept = $this->message($this->viewer, $friend, 'tea', receipt: ['recipient_deleted_at' => now(), 'recipient_purged_at' => now()]);

        $this->assertSame([$kept->getKey(), $sent->getKey(), $received->getKey()], $this->found('message', 'tea'));
    }

    public function test_a_found_message_is_quoted_without_openpne_3_decoration_tags(): void
    {
        $this->message(Member::factory()->create(), $this->viewer, '<op:b>green</op:b> tea');

        $this->actingAs($this->viewer)->get('/search/message?keyword=tea')
            ->assertInertia(fn ($page) => $page->where('entries.data.0.excerpt', 'green tea'));
    }

    public function test_a_message_names_the_conversation_it_opens_in(): void
    {
        [$friend, $second, $withdrawn] = Member::factory()->count(3)->create()->all();
        $received = $this->message($friend, $this->viewer, 'tea');
        $sent = $this->message($this->viewer, $friend, 'tea');
        $toTwo = $this->message($this->viewer, $withdrawn, 'tea');
        DirectMessageRecipient::factory()->create(['direct_message_id' => $toTwo->getKey(), 'recipient_id' => $second->getKey()]);
        $gone = $this->message($withdrawn, $this->viewer, 'tea');
        $withdrawn->delete();
        // A block leaves the conversation readable.
        $this->block($friend);

        $rows = array_map(fn (array $row): array => [$row['id'], $row['isOwn'], $row['counterpart']['id'] ?? null],
            $this->search('message', 'tea')->inertiaPage()['props']['entries']['data']);
        $this->assertSame([
            [$gone->getKey(), false, null],
            [$toTwo->getKey(), true, $second->getKey()],
            [$sent->getKey(), true, $friend->getKey()],
            [$received->getKey(), false, $friend->getKey()],
        ], $rows);

        foreach ($rows as [$id, , $counterpart]) {
            $this->get('/messages/'.($counterpart ?? 'withdrawn')."?m={$id}")->assertInertia(fn ($page) => $page->where('anchor', $id));
        }
    }

    public function test_a_letters_subject_is_searched_with_its_body(): void
    {
        $letter = $this->received('come along', ['subject' => 'Tea party']);

        $this->search('message', 'tea along')->assertInertia(fn ($page) => $page
            ->has('entries.data', 1)
            ->where('entries.data.0.id', $letter->getKey())
            ->where('entries.data.0.excerpt', 'Tea party come along'));
    }

    /** Each side is read by itself, so a page is cut from the two together. */
    public function test_pages_of_messages_take_from_both_sides_without_a_gap_or_a_repeat(): void
    {
        $friend = Member::factory()->create();
        $expected = [];
        foreach (range(1, 17) as $i) {
            $message = $i % 3 === 0 ? $this->message($this->viewer, $friend, 'tea') : $this->received('tea');
            array_unshift($expected, $message->getKey());
        }
        // Upgraded data may carry two receipts for one message.
        DirectMessageRecipient::factory()->create(['direct_message_id' => $expected[4], 'recipient_id' => $this->viewer->getKey()]);

        foreach ([3, 100] as $window) {
            $found = [];
            $before = null;
            $requests = 0;
            do {
                $page = app(SearchEntries::class)($this->viewer, SearchKind::Message, ['tea'], $before, $window, perPage: 4);
                $this->assertLessThanOrEqual(4, $page->rows->count());
                array_push($found, ...$page->rows->modelKeys());
                $before = $page->next;
            } while ($before !== null && ++$requests < 30);

            $this->assertSame($expected, $found);
        }
    }

    public function test_a_kind_the_site_switched_off_has_no_tab_and_answers_404(): void
    {
        $this->setSnsSetting(SnsSettingKey::DiarySearchEnabled, false);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTopicEnabled, false);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->actingAs($this->viewer);

        $this->get('/search/diary?keyword=tea')->assertNotFound();
        $this->get('/search/topic?keyword=tea')->assertNotFound();
        $this->get('/search/talk?keyword=tea')->assertNotFound();
        $this->get('/search/nothing?keyword=tea')->assertNotFound();
        $this->get('/search/timeline')->assertInertia(fn ($page) => $page->where('searchKinds', ['timeline', 'event', 'calendar', 'group', 'message']));
        $this->get('/member/search')->assertInertia(fn ($page) => $page->where('searchKinds', ['timeline', 'event', 'calendar', 'group', 'message']));
    }

    public function test_the_diary_search_period_holds_here_too(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 6, 15, 12));
        $this->setSnsSetting(SnsSettingKey::DiarySearchPeriodEnabled, true);
        $this->setSnsSetting(SnsSettingKey::DiarySearchPeriodDays, 7);
        $inside = Diary::factory()->create(['title' => 'tea', 'visibility' => Visibility::Members, 'created_at' => '2026-06-08 00:00:00']);
        Diary::factory()->create(['title' => 'tea', 'visibility' => Visibility::Members, 'created_at' => '2026-06-07 23:59:59']);

        $this->assertSame([$inside->getKey()], $this->found('diary', 'tea'));
    }

    public function test_a_refused_keyword_returns_to_the_empty_form_with_the_reason(): void
    {
        $this->search('timeline', str_repeat('あ', 101))->assertRedirect('/search/timeline')->assertSessionHas('error');
    }

    public function test_a_full_page_hands_on_from_its_last_row(): void
    {
        foreach (range(1, 21) as $i) {
            TimelinePost::factory()->create(['body' => "tea {$i}", 'visibility' => Visibility::Members, 'created_at' => '2026-06-01 09:00:00']);
        }

        $first = $this->search('timeline', 'tea')->assertInertia(fn ($page) => $page->has('entries.data', 20)->where('entries.searchedTo', null)->where('headUrl', null));
        $next = $first->viewData('page')['scrollProps']['entries']['nextPage'];

        $this->get('/search/timeline?'.http_build_query(['keyword' => 'tea', 'before' => $next]))
            ->assertInertia(fn ($page) => $page->has('entries.data', 1)->where('entries.data.0.body', 'tea 1')->where('headUrl', route('search.show', ['kind' => 'timeline', 'keyword' => 'tea'])));
    }

    /** A window can end at a row the reader may not see (docs/internals/search.md, "One window per request"). */
    public function test_a_cursor_tells_nothing_of_its_row_and_an_unreadable_one_is_the_head(): void
    {
        TimelinePost::factory()->count(21)->create(['body' => 'tea', 'visibility' => Visibility::Members, 'created_at' => '2026-06-01 09:00:00']);

        $next = $this->search('timeline', 'tea')->viewData('page')['scrollProps']['entries']['nextPage'];
        $this->assertStringNotContainsString('2026-06-01', $next.base64_decode($next));

        foreach (['2026-06-01T09:00:00+00:00|1', 'x', ['x']] as $before) {
            $this->get('/search/timeline?'.http_build_query(['keyword' => 'tea', 'before' => $before]))
                ->assertInertia(fn ($page) => $page->has('entries.data', 20)->where('headUrl', null));
        }
    }

    public function test_a_row_read_twice_replaces_the_one_already_listed(): void
    {
        $this->assertContains('entries.data.id', $this->search('topic', 'tea')->viewData('page')['matchPropsOn']);
    }

    /** Rows sharing a second straddle the windows' edges, and the reader may see only some of the rows a window counts. */
    #[DataProvider('kinds')]
    public function test_windows_meet_without_a_gap_or_a_repeat(string $kind): void
    {
        $group = Group::factory()->create(['name' => 'plain', 'topic_read_access' => TopicReadAccess::Everyone, 'created_at' => '2020-01-01 00:00:00']);
        $this->join($group);
        $expected = [];
        foreach (range(1, 14) as $i) {
            $at = CarbonImmutable::create(2026, 6, 1)->addSeconds(intdiv($i, 4));
            $word = in_array($i, [2, 3, 11], true) ? "tea {$i}" : "none {$i}";
            $row = match ($kind) {
                'diary' => Diary::factory()->create(['title' => $word, 'body' => 'x', 'visibility' => Visibility::Members, 'created_at' => $at]),
                'timeline' => TimelinePost::factory()->create(['body' => $word, 'visibility' => $i === 7 ? Visibility::Private : Visibility::Members, 'created_at' => $at]),
                'topic' => GroupTopic::factory()->for($group)->create(['name' => $word, 'body' => 'x', 'bumped_at' => $at]),
                'event' => GroupEvent::factory()->for($group)->create(['name' => $word, 'body' => 'x', 'bumped_at' => $at]),
                'calendar' => $this->planned($group, ['title' => $word, 'start_date' => $day = CarbonImmutable::create(2026, 6, 1)->addDays(intdiv($i, 4)), 'end_date' => $day]),
                'group' => Group::factory()->create(['name' => $word, 'created_at' => $at]),
                'talk' => $this->talk($group, $word, ['created_at' => $at]),
                'message' => $this->received($word, ['created_at' => $at]),
            };
            if (str_starts_with($word, 'tea')) {
                array_unshift($expected, $row->getKey());
            }
        }

        $found = [];
        $before = null;
        $stops = [];
        do {
            $page = app(SearchEntries::class)($this->viewer, SearchKind::from($kind), ['tea'], $before, window: 3);
            array_push($found, ...$page->rows->modelKeys());
            $stops[] = $page->searchedTo !== null;
            $before = $page->next;
        } while ($before !== null && count($stops) < 20);

        $this->assertSame($expected, $found);
        // 14 rows, or 15 with the group the boards hang from: five requests of three, the last at the end.
        $this->assertSame([true, true, true, true, false], $stops);
    }

    /** @return TestResponse<Response> */
    private function search(string $kind, string $keyword): TestResponse
    {
        return $this->actingAs($this->viewer)->get("/search/{$kind}?".http_build_query(['keyword' => $keyword]));
    }

    /** @return list<int> */
    private function found(string $kind, string $keyword): array
    {
        return array_column($this->search($kind, $keyword)->assertOk()->inertiaPage()['props']['entries']['data'], 'id');
    }

    private function join(Group $group): GroupMember
    {
        return GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $this->viewer->getKey()]);
    }

    /** @param  array<string, mixed>  $more */
    private function talk(Group $group, string $body, array $more = []): GroupMessage
    {
        return GroupMessage::factory()->for($group)->create(['body' => $body, ...$more]);
    }

    /** @param  array<string, mixed>  $more */
    private function received(string $body, array $more = []): DirectMessage
    {
        return $this->message(Member::factory()->create(), $this->viewer, $body, $more);
    }

    /**
     * @param  array<string, mixed>  $more
     * @param  array<string, mixed>  $receipt
     */
    private function message(Member $from, Member $to, string $body, array $more = [], array $receipt = []): DirectMessage
    {
        $message = DirectMessage::factory()->create(['sender_id' => $from->getKey(), 'subject' => null, 'body' => $body, ...$more]);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $to->getKey(), ...$receipt]);

        return $message;
    }

    private function block(Member $blocker): void
    {
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $this->viewer->getKey(), 'created_at' => now()]);
    }
}
