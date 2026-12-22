<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications\Classic;

use App\Features\Member\MemberConfigCategory;
use App\Features\Notifications\NotificationCenterWindow;
use App\Models\Diary;
use App\Models\Member;
use App\Notifications\Diary\DiaryCommentedNotification;
use App\Notifications\Diary\DiaryPostedNotification;
use App\Notifications\DirectMessage\DirectMessageReceivedNotification;
use App\Notifications\Friend\FriendRequestAcceptedNotification;
use App\Notifications\Friend\FriendRequestedNotification;
use App\Support\Stream\StreamCursor;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** There is no OpenPNE 3 screen behind this feed, so what is asserted is its own contract, not parity. */
class NotificationFeedListTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_feed_lists_each_row_as_a_post_to_the_open_route(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);

        $response = $this->actingAs($viewer)->get('/notifications')->assertOk();

        $response->assertViewIs('notifications.index')
            ->assertSee('class="dparts recentList"', false)
            ->assertSee(__(':name sent you a %friend% request.', ['name' => $actor->name]))
            ->assertSee('<form method="POST" action="'.route('notifications.open', $row->getKey()).'" class="notificationFeedRow">', false)
            ->assertSee('name="_token"', false);
    }

    public function test_an_unread_row_is_emphasised_and_a_read_one_is_not(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);
        $this->seedRow($viewer, 'friend_request_accepted', ['accepter_id' => $actor->getKey()], readAt: now());

        $body = (string) $this->actingAs($viewer)->get('/notifications')->assertOk()->getContent();

        $unread = e(__(':name sent you a %friend% request.', ['name' => $actor->name]));
        $read = e(__(':name accepted your %friend% request.', ['name' => $actor->name]));

        $this->assertStringContainsString('<strong>'.$unread.'</strong>', $body);
        $this->assertStringNotContainsString('<strong>'.$read.'</strong>', $body);
        $this->assertStringContainsString($read, $body);
    }

    public function test_a_row_quotes_what_it_is_about_as_text_and_not_once_it_is_hidden(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $diary = Diary::factory()->create(['member_id' => $actor->getKey(), 'title' => '<b>Lunch</b>', 'body' => 'Curry']);
        $this->seedRow($viewer, 'diary_posted', ['author_id' => $actor->getKey(), 'diary_id' => $diary->getKey()]);

        $this->actingAs($viewer)->get('/notifications')->assertOk()
            ->assertSee('<div class="notificationFeedExcerpt">'.e('<b>Lunch</b>')."\nCurry</div>", false);

        $diary->update(['visibility' => Visibility::Private]);

        $this->actingAs($viewer)->get('/notifications')->assertOk()
            ->assertDontSee('class="notificationFeedExcerpt"', false)
            ->assertDontSee('Curry');
    }

    public function test_only_the_feed_refreshes_itself_after_a_back_forward_restore(): void
    {
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)->get('/notifications')
            ->assertOk()
            ->assertSee('js/classic-refresh-on-restore.js', false);

        $this->actingAs($viewer)->get('/')
            ->assertOk()
            ->assertDontSee('js/classic-refresh-on-restore.js', false);
    }

    public function test_the_pager_brackets_the_list_once_there_is_an_older_page(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        foreach (range(1, 31) as $i) {
            $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()], createdAt: now()->subMinutes(31 - $i));
        }

        $head = (string) $this->actingAs($viewer)->get('/notifications')->assertOk()->getContent();

        $this->assertSame(2, substr_count($head, 'class="pagerRelative"'));
        $this->assertLessThan(strpos($head, '<dl>'), strpos($head, 'class="pagerRelative"'));
        $this->assertGreaterThan(strrpos($head, '</dl>'), strrpos($head, 'class="pagerRelative"'));
        $this->assertStringNotContainsString('<p class="prev">', $head);
        preg_match('/<p class="next"><a href="([^"]+)">/', $head, $m);
        $this->assertStringContainsString('/notifications?before=', html_entity_decode($m[1]));

        $older = (string) $this->actingAs($viewer)->get(html_entity_decode($m[1]))->assertOk()->getContent();
        $this->assertSame(1, substr_count($older, '<dl>'));
        $this->assertStringContainsString('<p class="prev"><a href="'.e(route('notifications.index')).'">', $older);
        $this->assertStringNotContainsString('<p class="next">', $older);
    }

    public function test_an_older_page_whose_rows_are_gone_still_leads_back_to_the_head(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()], createdAt: now()->subHour());
        $cursor = (string) StreamCursor::of($row);
        $row->delete();

        $this->actingAs($viewer)->get('/notifications?before='.urlencode($cursor))->assertOk()
            ->assertSee(__('No older notifications.'))
            ->assertDontSee(__('No notifications yet.'))
            ->assertSee('<p class="prev"><a href="'.e(route('notifications.index')).'">', false);
    }

    public function test_a_single_page_draws_no_pager(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);

        $this->actingAs($viewer)->get('/notifications')->assertOk()->assertSee('<dl>', false)->assertDontSee('class="pagerRelative"', false);
    }

    public function test_mark_all_shows_only_while_something_is_unread(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);

        $this->actingAs($viewer)->get('/notifications')
            ->assertSee('action="'.route('notifications.readAll').'"', false)
            ->assertSee(__('Mark all as read'));

        $row->markAsRead();
        $this->freshRequestState(); // the count is memoized per request, and this is the next one

        $this->actingAs($viewer)->get('/notifications')
            ->assertDontSee('action="'.route('notifications.readAll').'"', false);
    }

    public function test_a_row_posts_through_to_the_open_action(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);

        $this->actingAs($viewer)->get('/notifications')->assertOk();
        $this->actingAs($viewer)->post(route('notifications.open', $row->getKey()))
            ->assertRedirect('/friend/requests');

        $this->assertNotNull($row->fresh()->read_at);
    }

    public function test_mark_all_survives_an_unread_row_older_than_the_centers_window(): void
    {
        $viewer = Member::factory()->create();
        $this->seedRow($viewer, 'diary_commented', [], createdAt: now()->subSecond());
        foreach (range(1, NotificationCenterWindow::LIMIT) as $ignored) {
            $this->seedRow($viewer, 'diary_commented', [], readAt: now());
        }

        // The center's panel lists the newest 20, all read; its badge and the feed's mark-all still reach the older row.
        $this->actingAs($viewer)->get('/notifications')
            ->assertOk()
            ->assertSee('<span id="nc_icon3">1</span>', false)
            ->assertSee('action="'.route('notifications.readAll').'"', false);
    }

    public function test_an_empty_feed_says_so_and_drops_the_pager(): void
    {
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)->get('/notifications')
            ->assertOk()
            ->assertSee(__('No notifications yet.'))
            ->assertDontSee('class="pagerRelative"', false);
    }

    public function test_the_settings_link_shows_whether_or_not_the_feed_has_rows(): void
    {
        $viewer = Member::factory()->create();
        $settings = route('member.config', ['category' => MemberConfigCategory::Notification->value]);

        $this->actingAs($viewer)->get('/notifications')
            ->assertOk()
            ->assertSee('href="'.$settings.'"', false)
            ->assertSee(__('Notification settings'));

        $this->seedRow($viewer, 'diary_commented', []);

        $this->actingAs($viewer)->get('/notifications')
            ->assertOk()
            ->assertSee('href="'.$settings.'"', false);
    }

    /**
     * The message kind is the canary: resolving its target reads the inbox receipt, which a per-row
     * evaluation would show up as one query per row.
     */
    public function test_a_page_of_rows_costs_what_a_handful_does(): void
    {
        $few = $this->memberWithMessageRows(3);
        $many = $this->memberWithMessageRows(12);

        $this->assertSame($this->queryCountFor($few), $this->queryCountFor($many));
    }

    private function memberWithMessageRows(int $count): Member
    {
        $viewer = Member::factory()->create();
        foreach (Member::factory()->count($count)->create() as $index => $sender) {
            $this->seedRow($viewer, 'direct_message_received', [
                'sender_id' => $sender->getKey(),
                'direct_message_id' => $index + 1,
            ]);
        }

        return $viewer;
    }

    private function queryCountFor(Member $viewer): int
    {
        $this->actingAs($viewer)->get('/notifications')->assertOk(); // warm the process-wide caches first
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->get('/notifications')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /** @param array<string, mixed> $data */
    private function seedRow(Member $member, string $kind, array $data, ?\DateTimeInterface $readAt = null, ?\DateTimeInterface $createdAt = null): DatabaseNotification
    {
        /** @var DatabaseNotification $row */
        $row = $member->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => match ($kind) {
                'diary_posted' => DiaryPostedNotification::class,
                'direct_message_received' => DirectMessageReceivedNotification::class,
                'friend_requested' => FriendRequestedNotification::class,
                'friend_request_accepted' => FriendRequestAcceptedNotification::class,
                'diary_commented' => DiaryCommentedNotification::class,
            },
            'data' => ['kind' => $kind, ...$data],
            'read_at' => $readAt,
            'created_at' => $createdAt ?? now(),
        ]);

        return $row;
    }
}
