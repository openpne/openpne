<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

class ClassicTalkPollTest extends TalkTestCase
{
    private const FETCH = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'classic_default']);
    }

    private function message(Group $group, Member $author, string $body, string $at): GroupMessage
    {
        return GroupMessage::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $author->getKey(),
            'body' => $body,
            'created_at' => Carbon::parse($at),
            'updated_at' => Carbon::parse($at),
        ]);
    }

    private function poll(GroupMessage $after): string
    {
        return route('group.talk.rows', ['group' => $after->group_id, 'after' => (string) GroupTalkCursor::of($after)]);
    }

    private function nextOf(TestResponse $response): ?string
    {
        $link = $response->headers->get('Link');

        return $link === null ? null : substr($link, 1, strpos($link, '>') - 1);
    }

    private function readThrough(Group $group, Member $member): int
    {
        return (int) DB::table('group_members')->where('group_id', $group->getKey())->where('member_id', $member->getKey())->value('talk_read_message_id');
    }

    public function test_the_head_page_names_where_to_poll_and_an_older_page_does_not(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $older = $this->message($group, $author, 'older', '2026-12-01 10:00:00');
        $head = $this->message($group, $author, 'head', '2026-12-01 10:01:00');

        $this->actingAs($author)->get(route('group.talk.show', $group))->assertOk()
            ->assertSee('data-timeline-poll="'.e($this->poll($head)).'"', false)
            ->assertSee('data-timeline-poll-read="'.e(route('group.talk.read', $group)).'"', false);
        $this->actingAs($author)->get(route('group.talk.show', ['group' => $group, 'before' => (string) GroupTalkCursor::of($head)]))->assertOk()
            ->assertSee('older')->assertDontSee('data-timeline-poll', false);
    }

    public function test_an_empty_room_is_polled_from_before_every_message(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $origin = route('group.talk.rows', ['group' => $group, 'after' => (string) new GroupTalkCursor(CarbonImmutable::createFromTimestamp(0, date_default_timezone_get()), 0)]);
        $this->actingAs($author)->get(route('group.talk.show', $group))->assertOk()
            ->assertSee('data-timeline-poll="'.e($origin).'"', false);

        $this->message($group, $author, 'first words', '2026-12-01 10:00:00');
        $this->actingAs($author)->withHeaders(self::FETCH)->get($origin)->assertOk()->assertSee('first words');
    }

    public function test_a_poll_answers_the_messages_after_the_head_newest_first_and_leaves_them_unread(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->memberOf($group);
        $head = $this->message($group, $author, 'head', '2026-12-01 10:00:00');
        $this->message($group, $author, 'second', '2026-12-01 10:01:00');
        $newest = $this->message($group, $author, 'third', '2026-12-01 10:02:00');
        DB::table('group_members')->where('group_id', $group->getKey())->where('member_id', $reader->getKey())
            ->update(['talk_read_at' => Carbon::parse('2026-11-01 00:00:00'), 'talk_read_message_id' => $head->getKey()]);

        $response = $this->actingAs($reader)->withHeaders(self::FETCH)->get($this->poll($head))->assertOk();

        $response->assertSeeInOrder(['third', 'second'])->assertDontSee('data-timeline-id="'.$head->getKey().'"', false);
        $this->assertSame($this->poll($newest), $this->nextOf($response));
        $this->assertSame((int) $head->getKey(), $this->readThrough($group, $reader));

        $quiet = $this->actingAs($reader)->withHeaders(self::FETCH)->get($this->nextOf($response))->assertOk();
        $quiet->assertDontSee('data-timeline-id', false);
        $this->assertSame($this->poll($newest), $this->nextOf($quiet));
    }

    public function test_a_reader_who_may_not_post_is_answered_and_offered_no_read_mark(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $outsider = Member::factory()->create();
        $head = $this->message($group, $author, 'head', '2026-12-01 10:00:00');
        $this->message($group, $author, 'later', '2026-12-01 10:01:00');

        $this->actingAs($outsider)->get(route('group.talk.show', $group))->assertOk()
            ->assertSee('data-timeline-poll=', false)->assertDontSee('data-timeline-poll-read', false);
        $this->actingAs($outsider)->withHeaders(self::FETCH)->get($this->poll($head))->assertOk()->assertSee('later');
        $this->assertSame(0, DB::table('group_members')->where('member_id', $outsider->getKey())->count());
    }

    public function test_an_after_that_does_not_parse_is_refused(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);

        foreach (['garbage', 'nope|1', ''] as $after) {
            $this->actingAs($member)->withHeaders(self::FETCH)->get(route('group.talk.rows', $group).'?after='.$after)->assertStatus(400);
        }
        $this->actingAs($member)->withHeaders(self::FETCH)->get(route('group.talk.rows', ['group' => $group, 'before' => 'garbage']))->assertOk();
    }

    public function test_a_members_only_room_is_not_polled_by_an_outsider(): void
    {
        $group = $this->group(TopicReadAccess::MembersOnly);
        $head = $this->message($group, $this->memberOf($group), 'head', '2026-12-01 10:00:00');

        $this->actingAs(Member::factory()->create())->withHeaders(self::FETCH)->get($this->poll($head))->assertNotFound();
    }

    public function test_a_burst_within_one_second_past_a_page_arrives_over_two_polls_with_none_lost(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $head = $this->message($group, $author, 'head', '2026-12-01 10:00:00');
        $burst = collect(range(1, 55))->map(fn (int $n): int => (int) $this->message($group, $author, "burst {$n}", '2026-12-01 10:01:00')->getKey());

        $first = $this->actingAs($author)->withHeaders(self::FETCH)->get($this->poll($head))->assertOk();
        $second = $this->actingAs($author)->withHeaders(self::FETCH)->get($this->nextOf($first))->assertOk();

        preg_match_all('/data-timeline-id="(\d+)"/', $first->getContent().$second->getContent(), $ids);
        $this->assertSame($burst->sort()->values()->all(), collect($ids[1])->map(static fn (string $id): int => (int) $id)->unique()->sort()->values()->all());
    }
}
