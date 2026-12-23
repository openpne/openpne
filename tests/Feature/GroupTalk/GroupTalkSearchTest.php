<?php

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\Queries\SearchGroupMessages;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** The search inside one group's talk (docs/internals/group-talk.md, "Search"). */
class GroupTalkSearchTest extends TalkTestCase
{
    public function test_it_finds_the_messages_of_this_group_that_hold_every_term(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        $older = $this->message($group, 'some green TEA', '2026-06-01 09:00:00');
        // Inserted later and written earlier, as an upgraded conversation can be.
        $oldest = $this->message($group, "tea\nand green", '2026-05-01 09:00:00');
        $this->message($group, 'black tea', '2026-06-02 09:00:00');
        $this->message($this->group(), 'green tea', '2026-06-03 09:00:00');

        $this->search($viewer, $group, 'green　tea')->assertInertia(fn ($page) => $page->component('group/talk/search')
            ->where('group.id', $group->getKey())
            ->where('openSections.talk', true)
            ->where('hasKeyword', true)
            ->has('entries.data', 2)
            ->where('entries.data.0.id', $older->getKey())
            ->where('entries.data.0.excerpt', 'some green TEA')
            ->where('entries.data.0.author.id', $older->member_id)
            ->where('entries.data.1.id', $oldest->getKey())
            ->where('entries.data.1.excerpt', 'tea and green')
            ->where('entries.searchedTo', null));
    }

    public function test_a_result_opens_the_talk_on_its_message(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        foreach (range(1, 70) as $i) {
            $message = $this->message($group, $i === 5 ? 'tea' : "n{$i}", CarbonImmutable::create(2026, 6, 1)->addMinutes($i));
            $found = $i === 5 ? $message : ($found ?? null);
        }

        $id = $this->search($viewer, $group, 'tea')->inertiaPage()['props']['entries']['data'][0]['id'];

        $this->assertSame($found->getKey(), $id);
        $this->get("/groups/{$group->getKey()}/talk?m={$id}")->assertInertia(fn ($page) => $page
            ->where('anchor.messageId', $id)
            ->where('page.messages.4.id', $id)
            ->where('page.hasNewer', true));
    }

    public function test_who_may_read_the_talk_may_search_it_and_no_one_else(): void
    {
        $open = $this->group();
        $closed = $this->group(TopicReadAccess::MembersOnly);
        $this->message($open, 'tea');
        $this->message($closed, 'tea');
        $stranger = Member::factory()->create();

        $this->get("/groups/{$open->getKey()}/talk/search?keyword=tea")->assertRedirect('/login');
        $this->search($stranger, $open, 'tea')->assertInertia(fn ($page) => $page->has('entries.data', 1));
        $this->search($stranger, $closed, 'tea')->assertNotFound();
        $this->search($this->memberOf($closed), $closed, 'tea')->assertInertia(fn ($page) => $page->has('entries.data', 1));
    }

    /** The conversation hides neither, so the search does not (docs/internals/group-talk.md, "History carries no per-row filter"). */
    public function test_a_withdrawn_or_blocking_authors_words_are_found_as_they_are_read(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        $blocker = $this->memberOf($group);
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);
        GroupMessage::factory()->for($group)->create(['member_id' => $blocker->getKey(), 'body' => 'tea', 'created_at' => '2026-06-01 09:00:00']);
        GroupMessage::factory()->for($group)->create(['member_id' => null, 'body' => 'tea', 'created_at' => '2026-06-01 08:00:00']);

        $this->search($viewer, $group, 'tea')->assertInertia(fn ($page) => $page
            ->has('entries.data', 2)
            ->where('entries.data.0.author.id', $blocker->getKey())
            ->where('entries.data.1.author', null));
    }

    public function test_a_blank_keyword_lists_nothing_and_a_refused_one_returns_to_the_form_with_the_reason(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        $this->message($group, 'tea');

        $this->search($viewer, $group, '　 ')->assertInertia(fn ($page) => $page->where('hasKeyword', false)->has('entries.data', 0));
        $this->search($viewer, $group, str_repeat('あ', 101))->assertRedirect("/groups/{$group->getKey()}/talk/search")->assertSessionHas('error');
    }

    public function test_it_goes_with_the_talk_unit(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);

        $this->search($viewer, $group, 'tea')->assertNotFound();
    }

    public function test_a_classic_reader_is_sent_to_the_talk(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $group = $this->group();

        $this->search($this->memberOf($group), $group, 'tea')->assertRedirect("/groups/{$group->getKey()}/talk");
    }

    public function test_a_full_page_hands_on_from_its_last_row(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        foreach (range(1, 21) as $i) {
            $this->message($group, "tea {$i}", '2026-06-01 09:00:00');
        }

        $first = $this->search($viewer, $group, 'tea')->assertInertia(fn ($page) => $page->has('entries.data', 20)->where('headUrl', null));
        $next = $first->viewData('page')['scrollProps']['entries']['nextPage'];

        $this->get("/groups/{$group->getKey()}/talk/search?".http_build_query(['keyword' => 'tea', 'before' => $next]))
            ->assertInertia(fn ($page) => $page->has('entries.data', 1)
                ->where('entries.data.0.excerpt', 'tea 1')
                ->where('headUrl', route('group.talk.search', ['group' => $group, 'keyword' => 'tea'])));
    }

    /** Another group's messages stand between these, and count towards no window. */
    public function test_windows_meet_without_a_gap_or_a_repeat(): void
    {
        $group = $this->group();
        $other = $this->group();
        $expected = [];
        foreach (range(1, 14) as $i) {
            $at = CarbonImmutable::create(2026, 6, 1)->addSeconds(intdiv($i, 4));
            $hit = in_array($i, [2, 3, 11], true);
            $message = $this->message($group, $hit ? 'tea' : 'none', $at);
            $this->message($other, 'tea', $at);
            if ($hit) {
                array_unshift($expected, $message->getKey());
            }
        }

        $found = [];
        $stops = [];
        $before = null;
        do {
            $page = app(SearchGroupMessages::class)($group, ['tea'], $before, window: 3);
            array_push($found, ...$page->rows->modelKeys());
            $stops[] = $page->searchedTo !== null;
            $before = $page->next;
        } while ($before !== null && count($stops) < 20);

        $this->assertSame($expected, $found);
        $this->assertSame([true, true, true, true, false], $stops);
    }

    private function message(Group $group, string $body, CarbonImmutable|string $at = '2026-06-01 09:00:00'): GroupMessage
    {
        return GroupMessage::factory()->for($group)->create(['body' => $body, 'created_at' => $at]);
    }

    /** @return TestResponse<Response> */
    private function search(Member $viewer, Group $group, string $keyword): TestResponse
    {
        return $this->actingAs($viewer)->get("/groups/{$group->getKey()}/talk/search?".http_build_query(['keyword' => $keyword]));
    }
}
