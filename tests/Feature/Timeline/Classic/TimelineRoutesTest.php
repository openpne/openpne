<?php

namespace Tests\Feature\Timeline\Classic;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\UpgradeState;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimelineRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_timeline_renders_with_op3_body_id_and_post_body(): void
    {
        $member = Member::factory()->create();
        TimelinePost::factory()->create(['member_id' => $member->getKey(), 'body' => 'Hello timeline']);

        $response = $this->actingAs($member)->get("/member/{$member->getKey()}/timeline");

        $response->assertOk();
        $response->assertSee('id="page_timeline_member"', false);
        $response->assertSee('Hello timeline');
    }

    public function test_member_timeline_404_when_owner_blocks_viewer(): void
    {
        [$owner, $viewer] = Member::factory()->count(2)->create()->all();
        TimelinePost::factory()->create(['member_id' => $owner->getKey()]);
        DB::table('member_blocks')->insert([
            'blocker_id' => $owner->getKey(),
            'blocked_id' => $viewer->getKey(),
            'created_at' => now(),
        ]);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}/timeline")->assertNotFound();
    }

    public function test_show_renders_with_op3_body_id(): void
    {
        $member = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $member->getKey(), 'body' => 'Permalinked']);

        $response = $this->actingAs($member)->get("/timeline/{$post->getKey()}");

        $response->assertOk();
        $response->assertSee('id="page_timeline_show"', false);
        $response->assertSee('Permalinked');
    }

    public function test_show_returns_404_for_non_viewable_post(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        $post = TimelinePost::factory()->private()->create(['member_id' => $bob->getKey()]);

        $this->actingAs($alice)->get("/timeline/{$post->getKey()}")->assertNotFound();
    }

    public function test_op3_permalink_redirects_to_canonical_show(): void
    {
        // OpenPNE 3 linked single posts at /timeline/show/id/:id; preserve that URL.
        $member = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $member->getKey()]);

        $this->actingAs($member)
            ->get("/timeline/show/id/{$post->getKey()}")
            ->assertRedirect("/timeline/{$post->getKey()}");
    }

    public function test_op3_permalink_does_not_tell_that_a_post_the_viewer_may_not_read_exists(): void
    {
        $post = TimelinePost::factory()->private()->create();

        $this->actingAs(Member::factory()->create())->get("/timeline/show/id/{$post->getKey()}")->assertNotFound();
        $this->actingAs($post->member)->get("/timeline/show/id/{$post->getKey()}")->assertRedirect("/timeline/{$post->getKey()}");
    }

    public function test_op3_permalink_of_a_community_activity_opens_the_talk_at_that_message(): void
    {
        $message = GroupMessage::factory()->create(['created_at' => '2018-01-01 09:00:00']);
        $this->recordTalkUpgrade();
        $talk = route('group.talk.show', ['group' => $message->group_id, 'm' => $message->id]);
        $member = Member::factory()->create();

        $this->actingAs($member)->get("/timeline/show/id/{$message->id}")->assertRedirect($talk);

        $this->setSnsSetting(SnsSettingKey::FeatureTimelineEnabled, false);
        $this->actingAs($member)->get("/timeline/show/id/{$message->id}")->assertRedirect($talk);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->actingAs($member)->get("/timeline/show/id/{$message->id}")->assertNotFound();
    }

    public function test_op3_permalink_does_not_name_the_group_of_a_message_the_viewer_may_not_read(): void
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $message = GroupMessage::factory()->create(['group_id' => $group->id, 'created_at' => '2018-01-01 09:00:00']);
        $this->recordTalkUpgrade();

        $this->actingAs(Member::factory()->create())->get("/timeline/show/id/{$message->id}")->assertNotFound();
        $this->actingAs(Member::factory()->create())->get('/timeline/show/id/99999999999999999999')->assertNotFound();
    }

    public function test_op3_permalink_does_not_open_a_message_written_after_the_upgrade(): void
    {
        $message = GroupMessage::factory()->create();
        $member = Member::factory()->create();

        $this->actingAs($member)->get("/timeline/show/id/{$message->id}")->assertNotFound();
        $this->recordTalkUpgrade();
        $this->actingAs($member)->get("/timeline/show/id/{$message->id}")->assertNotFound();
    }

    private function recordTalkUpgrade(): void
    {
        UpgradeState::create(['step_key' => 'GroupMessageUpgrade', 'status' => UpgradeState::STATUS_COMPLETED, 'finished_at' => now()->subDay()]);
    }
}
