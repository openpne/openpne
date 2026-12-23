<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\HomeIssue;
use App\Models\HomeIssueItem;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** docs/internals/home-issues.md, "Before the first issue". */
class HomeBeforeFirstIssueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-28 15:00:00');
        config(['openpne.surface_mode' => 'modern_only']);
    }

    public function test_a_site_nobody_has_written_on_lists_nothing(): void
    {
        $response = $this->actingAs(Member::factory()->create())->get('/')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('home/issue')->where('issue', null));

        $this->assertStringContainsString('"recent":{}', html_entity_decode((string) $response->getContent()));
    }

    public function test_the_newest_posts_of_every_kind_are_listed_newest_first_and_nothing_is_stored(): void
    {
        $diary = Diary::factory()->create(['created_at' => '2026-08-28 14:00:00']);
        $event = GroupEvent::factory()->create(['created_at' => '2026-08-28 13:00:00']);
        $post = TimelinePost::factory()->create(['created_at' => '2026-08-28 15:00:00']);
        // Older than the first issue reaches back: a site moved from OpenPNE 3 may hold nothing newer.
        $topic = GroupTopic::factory()->create(['created_at' => '2024-01-01 00:00:00']);

        $this->assertSame([
            "/timeline/{$post->getKey()}",
            "/diary/{$diary->getKey()}",
            "/events/{$event->getKey()}",
            "/topics/{$topic->getKey()}",
        ], $this->listed(Member::factory()->create()));

        $this->assertSame(0, HomeIssue::query()->count());
        $this->assertSame(0, HomeIssueItem::query()->count());
    }

    public function test_the_list_is_the_newest_eight_whatever_was_answered_most(): void
    {
        $replied = TimelinePost::factory()->create(['created_at' => '2026-08-28 10:00:00']);
        TimelinePost::factory()->count(3)->create(['in_reply_to_id' => $replied->getKey(), 'created_at' => '2026-08-28 14:59:00']);
        $newer = Diary::factory()->count(8)->create(['created_at' => '2026-08-28 11:00:00']);

        $this->assertSame(
            $newer->sortByDesc('id')->map(fn (Diary $diary): string => "/diary/{$diary->getKey()}")->values()->all(),
            $this->listed(Member::factory()->create()),
        );
    }

    public function test_only_what_every_member_may_read_is_listed_whoever_reads(): void
    {
        $author = Member::factory()->create();
        $friend = Member::factory()->create();
        foreach ([[$author, $friend], [$friend, $author]] as [$one, $other]) {
            DB::table('friendships')->insert(['member_id' => $one->getKey(), 'friend_id' => $other->getKey(), 'created_at' => now()]);
        }

        $closed = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupMember::factory()->create(['group_id' => $closed->getKey(), 'member_id' => $author->getKey()]);

        foreach ([Visibility::Friends, Visibility::Private] as $visibility) {
            Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => $visibility]);
            TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => $visibility]);
        }
        GroupTopic::factory()->create(['group_id' => $closed->getKey(), 'member_id' => $author->getKey()]);
        GroupEvent::factory()->create(['group_id' => $closed->getKey(), 'member_id' => $author->getKey()]);
        GroupMessage::factory()->create(['group_id' => $closed->getKey(), 'member_id' => $author->getKey()]);

        foreach ([$author, $friend, Member::factory()->create()] as $viewer) {
            $this->assertSame([], $this->recent($viewer));
        }

        $open = Diary::factory()->create(['visibility' => Visibility::Open]);
        $this->assertSame(["/diary/{$open->getKey()}"], $this->listed($friend));
    }

    public function test_an_author_who_blocks_the_reader_is_passed_over_and_does_not_empty_the_list(): void
    {
        $viewer = Member::factory()->create();
        $blocker = Member::factory()->create();
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);

        $diary = Diary::factory()->create(['created_at' => '2026-08-28 09:00:00']);
        $post = TimelinePost::factory()->create(['created_at' => '2026-08-28 08:00:00']);
        Diary::factory()->count(8)->create(['member_id' => $blocker->getKey(), 'created_at' => '2026-08-28 14:00:00']);
        TimelinePost::factory()->count(8)->create(['member_id' => $blocker->getKey(), 'created_at' => '2026-08-28 14:00:00']);

        $this->assertSame(["/diary/{$diary->getKey()}", "/timeline/{$post->getKey()}"], $this->listed($viewer));
        $this->assertCount(8, $this->listed($blocker));
    }

    public function test_an_open_room_talked_in_up_to_now_is_shown(): void
    {
        $group = Group::factory()->create();
        GroupMessage::factory()->create(['group_id' => $group->getKey(), 'body' => 'Hello there', 'created_at' => '2026-08-28 15:00:00']);
        GroupMessage::factory()->create(['created_at' => '2026-08-01 00:00:00']);

        $recent = $this->recent(Member::factory()->create());

        $this->assertArrayNotHasKey('stories', $recent);
        $this->assertCount(1, $recent['talkBursts']);
        $this->assertSame($group->getKey(), $recent['talkBursts'][0]['group']['id']);
        $this->assertSame('Hello there', $recent['talkBursts'][0]['messages'][0]['body']);
    }

    public function test_a_switched_off_unit_lists_nothing(): void
    {
        Diary::factory()->create();
        TimelinePost::factory()->create();
        GroupTopic::factory()->create();
        GroupEvent::factory()->create();
        GroupMessage::factory()->create();
        $units = [
            SnsSettingKey::FeatureDiaryEnabled,
            SnsSettingKey::FeatureTimelineEnabled,
            SnsSettingKey::FeatureGroupTopicEnabled,
            SnsSettingKey::FeatureGroupEventEnabled,
            SnsSettingKey::FeatureGroupTalkEnabled,
        ];
        foreach ($units as $unit) {
            $this->setSnsSetting($unit, false);
        }

        $this->assertSame([], $this->recent(Member::factory()->create()));
    }

    public function test_the_first_issue_ends_the_list(): void
    {
        $viewer = Member::factory()->create();
        $diary = Diary::factory()->create(['created_at' => '2026-08-28 14:00:00']);
        $this->assertSame(["/diary/{$diary->getKey()}"], $this->listed($viewer));

        Diary::factory()->create(['created_at' => '2026-08-29 07:00:00']);

        foreach (['2026-08-29 06:00:00', '2026-08-29 08:00:00'] as $now) {
            Carbon::setTestNow($now);
            $this->actingAs($viewer)->get('/')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->where('issue.date', '2026-08-28')
                ->has('issue.stories', 1)
                ->where('issue.stories.0.id', $diary->getKey())
                ->missing('recent'));
        }

        $this->actingAs($viewer)->get('/home/2026/08/28')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('home/archive')->missing('recent'));
    }

    public function test_a_full_list_costs_as_many_reads_as_a_short_one(): void
    {
        $viewer = Member::factory()->create();
        $seed = function (): void {
            foreach ([TimelinePost::class, Diary::class, GroupTopic::class, GroupEvent::class] as $model) {
                $model::factory()->create();
            }
        };

        $seed();
        $this->listed($viewer);
        $short = $this->reads($viewer);
        $seed();
        $this->assertCount(8, $this->listed($viewer));

        $this->assertSame($short, $this->reads($viewer));
    }

    private function reads(Member $viewer): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->get('/')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function recent(Member $viewer): array
    {
        return (array) $this->actingAs($viewer)->get('/')->assertOk()->inertiaProps('recent');
    }

    /** @return list<string> */
    private function listed(Member $viewer): array
    {
        return array_column($this->recent($viewer)['stories'] ?? [], 'href');
    }
}
