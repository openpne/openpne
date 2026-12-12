<?php

namespace Tests\Feature\GroupTopic;

use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GroupBoardSearchTest extends TestCase
{
    use RefreshDatabase;

    private Member $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->viewer = Member::factory()->create();
    }

    private function group(TopicReadAccess $access = TopicReadAccess::Everyone, bool $joined = false): Group
    {
        $group = Group::factory()->create(['topic_read_access' => $access]);
        // Someone else's seat, so a membership check that forgets the viewer still finds a row.
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => Member::factory()->create()->getKey(), 'role' => GroupRole::Admin]);
        if ($joined) {
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $this->viewer->getKey(), 'role' => GroupRole::Member]);
        }

        return $group;
    }

    private function topic(Group $group, string $name, string $body = 'body'): GroupTopic
    {
        return GroupTopic::factory()->create(['group_id' => $group->getKey(), 'name' => $name, 'body' => $body]);
    }

    private function event(Group $group, string $name, string $body = 'body'): GroupEvent
    {
        return GroupEvent::factory()->create(['group_id' => $group->getKey(), 'name' => $name, 'body' => $body]);
    }

    /** @return list<string> */
    private function names(string $url): array
    {
        $response = $this->actingAs($this->viewer)->get($url);
        $response->assertOk();
        preg_match_all('#<th>(?:Topic|Event) Name</th><td>([^<]*)<#', (string) $response->getContent(), $m);

        return $m[1];
    }

    public function test_the_site_wide_search_lists_what_the_viewer_may_read(): void
    {
        $this->topic($this->group(), 'open');
        $this->topic($this->group(TopicReadAccess::MembersOnly, joined: true), 'joined');
        $this->topic($this->group(TopicReadAccess::MembersOnly), 'closed');
        $pending = $this->group(TopicReadAccess::MembersOnly);
        DB::table('group_join_requests')->insert(['group_id' => $pending->getKey(), 'member_id' => $this->viewer->getKey(), 'created_at' => now()]);
        $this->topic($pending, 'pending');

        $this->assertEqualsCanonicalizing(['open', 'joined'], $this->names('/communityTopic/search'));
    }

    public function test_an_event_search_follows_the_same_reading_rule(): void
    {
        $this->event($this->group(), 'open');
        $this->event($this->group(TopicReadAccess::MembersOnly, joined: true), 'joined');
        $this->event($this->group(TopicReadAccess::MembersOnly), 'closed');

        $this->assertEqualsCanonicalizing(['open', 'joined'], $this->names('/communityEvent/search'));
    }

    public function test_a_group_search_stays_in_the_group_unless_asked_for_all(): void
    {
        $here = $this->group();
        $this->topic($here, 'here');
        $this->topic($this->group(), 'elsewhere');
        $this->topic($this->group(TopicReadAccess::MembersOnly), 'closed');

        $this->assertSame(['here'], $this->names("/communityTopic/search/{$here->getKey()}"));
        $this->assertEqualsCanonicalizing(['here', 'elsewhere'], $this->names("/communityTopic/search/{$here->getKey()}?target=all"));
    }

    public function test_an_unreadable_group_is_a_404_whatever_the_target(): void
    {
        $closed = $this->group(TopicReadAccess::MembersOnly);

        $this->actingAs($this->viewer)->get("/communityTopic/search/{$closed->getKey()}")->assertNotFound();
        $this->actingAs($this->viewer)->get("/communityTopic/search/{$closed->getKey()}?target=all")->assertNotFound();
    }

    public function test_every_term_must_match_the_name_or_the_body_and_wildcards_are_literal(): void
    {
        $group = $this->group();
        $this->topic($group, 'spring hike', 'meet at nine');
        $this->topic($group, 'spring picnic', 'bring food');
        $this->topic($group, '100% done');
        $this->topic($group, '100 points');

        $this->assertSame(['spring hike'], $this->names('/communityTopic/search?keyword='.urlencode('spring　nine')));
        $this->assertSame(['100% done'], $this->names('/communityTopic/search?keyword='.urlencode('100%')));
        $this->assertSame([], $this->names('/communityTopic/search?keyword=_'));
    }

    public function test_the_type_picks_the_board(): void
    {
        $group = $this->group();
        $this->topic($group, 'a topic');
        $this->event($group, 'an event');

        $this->assertSame(['an event'], $this->names('/communityEvent/search'));
        $this->assertSame(['a topic'], $this->names('/communityEvent/search?type=topic'));
        $this->assertSame(['an event'], $this->names('/communityTopic/search?type=event'));
        $this->assertSame(['a topic'], $this->names('/communityTopic/search?type[]=event'));
        $this->assertSame(['an event'], $this->names('/communityTopic/searchForm?search_module=event'));
        $this->assertSame(['a topic'], $this->names('/communityTopic/searchForm?search_module=bogus'));
    }

    public function test_a_board_switched_off_is_a_404_and_leaves_the_type_choices(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTopicEnabled, false);
        $this->event($this->group(), 'an event');

        $this->actingAs($this->viewer)->get('/communityTopic/search')->assertNotFound();
        $response = $this->actingAs($this->viewer)->get('/communityEvent/search');
        $response->assertOk()->assertSee('<option value="event" selected>', false)->assertDontSee('<option value="topic"', false);
    }

    public function test_the_pager_keeps_the_type_and_the_keyword(): void
    {
        $group = $this->group();
        foreach (range(1, 21) as $i) {
            $this->event($group, "trip {$i}");
        }

        $response = $this->actingAs($this->viewer)->get("/communityTopic/search/{$group->getKey()}?type=event&keyword=trip");

        $response->assertOk()->assertSee('type=event&amp;keyword=trip&amp;page=2', false);
    }

    public function test_a_keyword_too_long_returns_to_the_search_keeping_the_type_and_target(): void
    {
        $group = $this->group();

        $this->actingAs($this->viewer)
            ->get("/communityTopic/search/{$group->getKey()}?type=event&target=all&keyword=".str_repeat('a', 101))
            ->assertRedirect("/communityTopic/search/{$group->getKey()}?type=event&target=all")
            ->assertSessionHas('error');
    }

    public function test_a_keyword_too_long_on_the_search_form_url_returns_there_keeping_its_module(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTopicEnabled, false);

        $this->actingAs($this->viewer)
            ->get('/communityTopic/searchForm?search_module=event&keyword='.str_repeat('a', 101))
            ->assertRedirect('/communityTopic/searchForm?search_module=event');
        $this->actingAs($this->viewer)->get('/communityTopic/searchForm?search_module=event')
            ->assertOk()
            ->assertSee('Search with up to 100 characters.');
    }

    /** The count must apply the reading rule too, or an unreadable topic adds a page. */
    public function test_an_unreadable_topic_adds_no_page(): void
    {
        $open = $this->group();
        for ($i = 0; $i < 20; $i++) {
            $this->topic($open, "open {$i}");
        }
        $this->topic($this->group(TopicReadAccess::MembersOnly), 'closed');

        $this->actingAs($this->viewer)->get('/communityTopic/search')
            ->assertOk()
            ->assertDontSee('page=2', false);
    }

    public function test_results_come_newest_bumped_first(): void
    {
        $group = $this->group();
        foreach (['old' => 3, 'new' => 1, 'mid' => 2] as $name => $daysAgo) {
            $this->topic($group, $name)->forceFill(['bumped_at' => now()->subDays($daysAgo)])->save();
        }

        $this->assertSame(['new', 'mid', 'old'], $this->names('/communityTopic/search'));

        for ($i = 0; $i < 18; $i++) {
            $this->topic($group, "fresh {$i}");
        }
        $this->assertNotContains('old', $this->names('/communityTopic/search'));
    }

    public function test_a_result_links_to_its_record_and_names_its_group(): void
    {
        $group = Group::factory()->create(['name' => 'Hikers']);
        $topic = $this->topic($group, 'route');

        $this->actingAs($this->viewer)->get('/communityTopic/search')
            ->assertOk()
            ->assertSee('<body id="page_communityTopic_search"', false)
            ->assertSee(e(route('group.topics.show', $topic)), false)
            ->assertSee('<td>Hikers</td>', false);
    }

    public function test_the_entrances_reach_the_search(): void
    {
        $group = $this->group(joined: true);

        $this->actingAs($this->viewer)->get(route('group.show', $group))
            ->assertOk()
            ->assertDontSee('searchLine_1', false)
            ->assertSee('href="'.e(route('group.board_search.in_group', $group)).'"', false);
        $closed = $this->group(TopicReadAccess::MembersOnly);
        $this->actingAs($this->viewer)->get(route('group.show', $closed))
            ->assertOk()
            ->assertDontSee('href="'.e(route('group.board_search.in_group', $closed)).'"', false);
        $this->actingAs($this->viewer)->get(route('group.search'))
            ->assertOk()
            ->assertSee('href="'.e(route('group.board_search.topics')).'"', false);
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->topic($this->group(), 'open');

        $this->get('/communityTopic/search')->assertRedirect(route('login'));
    }

    public function test_modern_searches_inside_the_group(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $group = $this->group();
        $this->topic($group, 'spring hike');
        $this->topic($group, 'autumn');
        $this->topic($this->group(), 'spring elsewhere');

        $this->actingAs($this->viewer)->get("/groups/{$group->getKey()}/topics/search?keyword=spring")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('group/topic/index')
                ->where('keyword', 'spring')
                ->has('topics.data', 1)
                ->where('topics.data.0.name', 'spring hike'));
        $this->actingAs($this->viewer)->get("/groups/{$group->getKey()}/topics?keyword=spring")
            ->assertInertia(fn ($page) => $page->has('topics.data', 2)->missing('keyword'));
        $this->actingAs($this->viewer)->get("/groups/{$group->getKey()}/events/search?keyword=%E3%80%80")
            ->assertRedirect(route('group.events.index', $group));
        $closed = $this->group(TopicReadAccess::MembersOnly);
        $this->actingAs($this->viewer)->get("/groups/{$closed->getKey()}/topics/search?keyword=spring")->assertNotFound();
    }

    public function test_modern_follows_an_openpne3_search_url_to_its_own_screen(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $group = $this->group();

        $this->actingAs($this->viewer)->get("/communityTopic/search/{$group->getKey()}?type=event&keyword=x")
            ->assertRedirect(route('group.events.search', ['group' => $group, 'keyword' => 'x']));
        $this->actingAs($this->viewer)->get("/communityTopic/search/{$group->getKey()}?target=all&keyword=x")
            ->assertRedirect(route('group.topics.recent'));
        $this->actingAs($this->viewer)->get('/communityEvent/search?keyword=x')
            ->assertRedirect(route('group.events.recent'));
    }

    public function test_a_modern_search_url_opened_on_classic_goes_to_the_openpne3_one(): void
    {
        $group = $this->group();

        $this->actingAs($this->viewer)->get("/groups/{$group->getKey()}/events/search?keyword=x")
            ->assertRedirect(route('group.board_search.in_group', ['group' => $group, 'type' => 'event', 'keyword' => 'x']));
    }

    public function test_a_modern_keyword_too_long_lands_on_the_list_with_the_error(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $group = $this->group();

        $this->actingAs($this->viewer)->get("/groups/{$group->getKey()}/topics/search?keyword=".str_repeat('a', 101))
            ->assertRedirect(route('group.topics.index', $group))
            ->assertSessionHas('error');
    }
}
