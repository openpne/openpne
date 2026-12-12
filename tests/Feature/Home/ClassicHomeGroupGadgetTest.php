<?php

namespace Tests\Feature\Home;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Gadget;
use App\Models\GadgetConfig;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventMember;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Services\GadgetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The OpenPNE 3 opCommunityTopicPlugin home recent-list gadgets: recentGroupTopicComment,
 * recentGroupEventComment, and their SNS-wide (public groups) variants.
 */
class ClassicHomeGroupGadgetTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, string|int> $config */
    private function makeGadget(string $name, array $config = []): Gadget
    {
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => $name, 'sort_order' => 0]);
        foreach ($config as $key => $value) {
            GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => $key, 'value' => (string) $value]);
        }
        app(GadgetService::class)->clearCache();

        return $gadget;
    }

    private function join(Member $member, Group $group): void
    {
        GroupMember::factory()->member()->create([
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
        ]);
    }

    public function test_recent_group_topic_comment_renders_the_openpne3_dom(): void
    {
        $viewer = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'JoinedGroup']);
        $this->join($viewer, $group);
        $topic = GroupTopic::factory()->create([
            'group_id' => $group->getKey(),
            'name' => 'JoinedTopic',
            'bumped_at' => '2026-03-04 12:00:00',
        ]);
        GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey()]);
        $gadget = $this->makeGadget('recentGroupTopicComment');

        $this->actingAs($viewer)->get('/')
            ->assertOk()
            ->assertSee('id="homeRecentList_'.$gadget->id.'"', false)
            ->assertSee('class="dparts homeRecentList"', false)
            ->assertSee('Recently Posted Group Topics')        // h3 (en term rendering)
            ->assertSee('JoinedTopic(1)')                          // title + count, no separating space
            ->assertSee('(JoinedGroup)')                       // community name follows the link
            ->assertSee('March 4')                                 // bumped_at, not created_at
            ->assertSee('/topics/'.$topic->getKey(), false)
            ->assertSee('<ul class="moreInfo"><li><a href="'.route('group.topics.recent').'">More</a></li></ul>', false);
    }

    public function test_recent_group_topic_comment_hides_topics_from_communities_the_viewer_has_not_joined(): void
    {
        $viewer = Member::factory()->create();
        $joined = Group::factory()->create();
        $other = Group::factory()->create();
        $this->join($viewer, $joined);
        GroupTopic::factory()->create(['group_id' => $joined->getKey(), 'name' => 'JoinedTopic']);
        GroupTopic::factory()->create(['group_id' => $other->getKey(), 'name' => 'StrangerTopic']);
        $this->makeGadget('recentGroupTopicComment');

        $this->actingAs($viewer)->get('/')
            ->assertOk()
            ->assertSee('JoinedTopic(0)')
            ->assertDontSee('StrangerTopic');
    }

    public function test_recent_group_topic_comment_is_dropped_when_empty(): void
    {
        $viewer = Member::factory()->create();
        $this->makeGadget('recentGroupTopicComment');

        $this->actingAs($viewer)->get('/')
            ->assertOk()
            ->assertDontSee('homeRecentList', false);
    }

    public function test_recent_group_topic_comment_honors_the_col_config_and_ignores_the_page_query(): void
    {
        $viewer = Member::factory()->create();
        $group = Group::factory()->create();
        $this->join($viewer, $group);
        GroupTopic::factory()->create(['group_id' => $group->getKey(), 'name' => 'OldTopic', 'bumped_at' => '2026-01-01 00:00:00']);
        GroupTopic::factory()->create(['group_id' => $group->getKey(), 'name' => 'NewTopic', 'bumped_at' => '2026-03-01 00:00:00']);
        $this->makeGadget('recentGroupTopicComment', ['col' => 1]);

        // col=1 keeps only the newest; limit()->get() ignores the host page's ?page=.
        $this->actingAs($viewer)->get('/?page=2')
            ->assertOk()
            ->assertSee('NewTopic(0)')
            ->assertDontSee('OldTopic');
    }

    public function test_recent_community_event_comment_counts_comments_not_participants(): void
    {
        $viewer = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'EventGroup']);
        $this->join($viewer, $group);
        $event = GroupEvent::factory()->create([
            'group_id' => $group->getKey(),
            'name' => 'JoinedEvent',
            'bumped_at' => '2026-03-04 12:00:00',
        ]);
        GroupEventComment::factory()->count(2)->create(['group_event_id' => $event->getKey()]);
        GroupEventMember::factory()->count(3)->create(['group_event_id' => $event->getKey()]);
        $gadget = $this->makeGadget('recentGroupEventComment');

        $this->actingAs($viewer)->get('/')
            ->assertOk()
            ->assertSee('id="homeRecentList_'.$gadget->id.'"', false)
            ->assertSee('class="dparts homeRecentList"', false)
            ->assertSee('Recently Posted Group Events')     // h3
            ->assertSee('JoinedEvent(2)')                       // comment count (2), not participant count (3)
            ->assertSee('(EventGroup)')
            ->assertSee('/events/'.$event->getKey(), false)
            ->assertSee('<ul class="moreInfo"><li><a href="'.route('group.events.recent').'">More</a></li></ul>', false);
    }

    public function test_recent_group_topic_comment_sns_shows_public_communities_with_its_own_part_class(): void
    {
        $viewer = Member::factory()->create();
        $public = Group::factory()->create(['name' => 'PublicGroup', 'topic_read_access' => TopicReadAccess::Everyone]);
        $membersOnly = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupTopic::factory()->create(['group_id' => $public->getKey(), 'name' => 'PublicTopic']);
        GroupTopic::factory()->create(['group_id' => $membersOnly->getKey(), 'name' => 'PrivateTopic']);
        // The viewer joins neither: this gadget is viewer-independent.
        $this->makeGadget('recentGroupTopicCommentSns');

        $this->actingAs($viewer)->get('/')
            ->assertOk()
            ->assertSee('class="dparts topicRecentList homeRecentList"', false) // SNS-only parts-name class
            ->assertSee('Latest group topics across the SNS')               // h3
            ->assertSee('PublicTopic(0)')
            ->assertSee('(PublicGroup)')
            ->assertDontSee('PrivateTopic')                                     // members-only community excluded
            ->assertSee('href="'.route('group.board_search.topics').'"', false);
    }

    public function test_recent_community_event_comment_sns_shows_public_communities_with_its_own_part_class(): void
    {
        $viewer = Member::factory()->create();
        $public = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        $membersOnly = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupEvent::factory()->create(['group_id' => $public->getKey(), 'name' => 'PublicEvent']);
        GroupEvent::factory()->create(['group_id' => $membersOnly->getKey(), 'name' => 'PrivateEvent']);
        $this->makeGadget('recentGroupEventCommentSns');

        $this->actingAs($viewer)->get('/')
            ->assertOk()
            ->assertSee('class="dparts eventRecentList homeRecentList"', false)
            ->assertSee('Latest group events across the SNS')
            ->assertSee('PublicEvent(0)')
            ->assertDontSee('PrivateEvent')
            ->assertSee('href="'.e(route('group.board_search.events', ['type' => 'event'])).'"', false);
    }

    public function test_japanese_headings_render_the_default_term(): void
    {
        $viewer = Member::factory()->create(['locale' => 'ja']);
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        $this->join($viewer, $group);
        GroupTopic::factory()->create(['group_id' => $group->getKey()]);
        $this->makeGadget('recentGroupTopicComment');

        $this->actingAs($viewer)->get('/')
            ->assertOk()
            ->assertSee('グループ最新書き込み')
            ->assertSee('<a href="'.route('group.topics.recent').'">もっと見る</a>', false);
    }
}
