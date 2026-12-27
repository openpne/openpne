<?php

declare(strict_types=1);

namespace Tests\Feature\Offline;

use App\Features\GroupTopic\TopicReadAccess;
use App\Http\Middleware\KeepPageForDevice;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Vendor\DatabaseNotification;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** What the site tells a device that keeps its pages (docs/internals/offline.md). */
class OfflinePagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSnsSetting(SnsSettingKey::FeatureOfflineEnabled, true);
    }

    /** @return array<string, string> */
    private function stamps(Member $viewer, string $also = ''): array
    {
        $this->travel(5)->seconds(); // a change of just now is told twice (PageNumbers::tally)
        $this->app->forgetScopedInstances();
        $pages = $this->actingAs($viewer)->getJson('/offline/pages?also='.urlencode($also))->assertOk()->json('pages');

        return array_filter($pages, fn (string $address): bool => preg_match('#^/(?!member)\w+/\d+$#', $address) === 1, ARRAY_FILTER_USE_KEY);
    }

    private function joined(Member $member, ?Group $group = null): Group
    {
        $group ??= Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        return $group;
    }

    public function test_a_stamp_changes_with_what_the_page_shows_and_not_otherwise(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create();
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        $address = "/diary/{$diary->getKey()}";
        $seen = [$this->stamps($viewer)[$address]];
        $this->assertSame($seen[0], $this->stamps($viewer)[$address]);

        $comment = DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'member_id' => $author->getKey()]);
        $seen[] = $this->stamps($viewer)[$address];
        $comment->reactions()->create(['member_id' => $viewer->getKey(), 'emoji' => '👍']);
        $seen[] = $this->stamps($viewer)[$address];
        $diary->reactions()->create(['member_id' => $viewer->getKey(), 'emoji' => '👍']);
        $seen[] = $this->stamps($viewer)[$address];
        $image = $diary->images()->create(['file_id' => File::factory()->create()->getKey(), 'number' => 1]);
        $withPicture = $this->stamps($viewer)[$address];
        $image->delete();
        $this->assertNotSame($withPicture, $this->stamps($viewer)[$address]);
        $this->travel(1)->minutes();
        $diary->update(['body' => 'taken back']);
        $seen[] = $this->stamps($viewer)[$address];

        $this->assertCount(5, array_unique($seen));
        $diary->reactions()->delete();
        $comment->delete();
        $this->assertNotContains($this->stamps($viewer)[$address], $seen);
    }

    public function test_a_page_the_viewer_may_no_longer_open_has_no_stamp(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create();
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        $group = $this->joined($viewer);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $also = "/diary/{$diary->getKey()} /topics/{$topic->getKey()}";
        $this->assertEqualsCanonicalizing(["/groups/{$group->getKey()}", "/diary/{$diary->getKey()}", "/topics/{$topic->getKey()}"], array_keys($this->stamps($viewer, $also)));

        $diary->update(['visibility' => Visibility::Private]);
        GroupMember::query()->where('member_id', $viewer->getKey())->delete();

        $this->assertSame([], $this->stamps($viewer, $also));
    }

    public function test_a_diary_tells_of_the_one_beside_it_which_it_names(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create();
        [$older, $newer] = Diary::factory()->count(2)->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        $before = $this->stamps($viewer)["/diary/{$newer->getKey()}"];

        $older->update(['visibility' => Visibility::Private]);

        $this->assertNotSame($before, $this->stamps($viewer)["/diary/{$newer->getKey()}"]);
    }

    public function test_an_event_tells_of_who_takes_part_and_a_topic_of_a_comment_taken_away(): void
    {
        $viewer = Member::factory()->create();
        $group = $this->joined($viewer);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $comment = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $viewer->getKey()]);
        $before = $this->stamps($viewer);

        DB::table('group_event_members')->insert(['group_event_id' => $event->getKey(), 'member_id' => $viewer->getKey(), 'created_at' => now(), 'updated_at' => now()]);
        $comment->delete();
        $after = $this->stamps($viewer);

        $this->assertNotSame($before["/events/{$event->getKey()}"], $after["/events/{$event->getKey()}"]);
        $this->assertNotSame($before["/topics/{$topic->getKey()}"], $after["/topics/{$topic->getKey()}"]);
    }

    public function test_odd_addresses_are_passed_over(): void
    {
        $viewer = Member::factory()->create();

        $this->assertSame([], $this->stamps($viewer, "/diary/99999999999999999999 /diary/1' /diary/x ../ /diary/7"));
        $this->actingAs($viewer)->getJson('/offline/pages?also[]=1')->assertOk();
    }

    public function test_a_page_read_to_be_kept_marks_nothing_read_and_writes_no_session(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create();
        $diary = Diary::factory()->create(['member_id' => $viewer->getKey(), 'visibility' => Visibility::Members]);
        $this->commentNotice($viewer, $diary, $author);
        $this->actingAs($viewer)->withSession(['status' => 'said once']);

        $this->get("/diary/{$diary->getKey()}", [KeepPageForDevice::HEADER => '1'])->assertOk();
        $this->assertNull(DatabaseNotification::query()->sole()->read_at);
        $this->assertInstanceOf(NullSessionHandler::class, session()->driver()->getHandler());

        $this->get("/diary/{$diary->getKey()}")->assertOk();
        $this->assertNotNull(DatabaseNotification::query()->sole()->read_at, 'an ordinary view does');
    }

    private function commentNotice(Member $viewer, Diary $diary, Member $author): void
    {
        $this->actingAs($author)->post("/diary/{$diary->getKey()}/comment/create", ['body' => 'hello']);
        $this->assertSame(1, DatabaseNotification::query()->where('notifiable_id', $viewer->getKey())->count());
    }

    public function test_a_guest_is_refused_and_a_site_without_it_has_no_such_address(): void
    {
        $this->getJson('/offline/pages')->assertUnauthorized();
        $this->setSnsSetting(SnsSettingKey::FeatureOfflineEnabled, false);
        $this->actingAs(Member::factory()->create())->getJson('/offline/pages')->assertNotFound();
    }

    public function test_a_page_says_whom_it_was_made_for_on_both_looks_and_one_read_to_be_kept_sets_no_cookie(): void
    {
        $member = Member::factory()->create();
        $this->get('/login')->assertOk()->assertHeader(KeepPageForDevice::MEMBER, '0');

        foreach (['modern_default', 'classic_default'] as $look) {
            config(['openpne.surface_mode' => $look]);
            $this->actingAs($member)->get('/diary/list')->assertOk()->assertHeader(KeepPageForDevice::MEMBER, (string) $member->getKey());
        }

        $this->assertNotSame([], $this->get('/diary/list')->headers->getCookies());
        $this->assertSame([], $this->get('/diary/list', [KeepPageForDevice::HEADER => '1'])->assertOk()->headers->getCookies());
    }
}
