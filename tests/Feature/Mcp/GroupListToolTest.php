<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;

class GroupListToolTest extends McpTestCase
{
    public function test_it_names_every_group_and_says_which_may_be_read(): void
    {
        $member = Member::factory()->create();
        $open = Group::factory()->create(['name' => 'Hikers', 'topic_read_access' => TopicReadAccess::Everyone]);
        $closed = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $own = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupMember::factory()->create(['group_id' => $own->id, 'member_id' => $member->id]);
        GroupMember::factory()->create(['group_id' => $closed->id]);

        $groups = $this->answer($member)['groups'];

        $this->assertSame([[$own->id, true, true], [$closed->id, false, false], [$open->id, false, true]],
            array_map(static fn (array $group): array => [$group['groupId'], $group['joined'], $group['readable']], $groups));
        $this->assertSame(['Hikers', 0], [$groups[2]['name'], $groups[2]['memberCount']]);
    }

    public function test_it_goes_page_by_page(): void
    {
        Group::factory()->count(21)->create();
        $member = Member::factory()->create();
        [$first, $second] = [$this->answer($member, ['page' => 1]), $this->answer($member, ['page' => 2])];

        $this->assertSame([20, true], [count($first['groups']), $first['hasMore']]);
        $this->assertSame([1, false], [count($second['groups']), $second['hasMore']]);
    }

    public function test_a_long_description_is_cut_by_characters(): void
    {
        $this->assertSame(str_repeat('山', 100).'…', $this->describedAs(str_repeat('山', 101)));
        $this->assertSame(str_repeat('山', 100), $this->describedAs(str_repeat('山', 100)));
    }

    public function test_it_counts_as_a_search(): void
    {
        config(['openpne.throttle.search' => 1]);
        $member = Member::factory()->create();
        $this->answer($member);

        $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list-groups', 'arguments' => (object) []],
        ], ['Authorization' => 'Bearer '.$this->token($member)])->assertOk()->assertJsonPath('result.isError', true);
    }

    private function describedAs(string $description): string
    {
        Group::factory()->create(['description' => $description]);

        return $this->answer(Member::factory()->create())['groups'][0]['description'];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function answer(Member $member, array $arguments = []): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list-groups', 'arguments' => $arguments],
        ], ['Authorization' => 'Bearer '.$this->token($member)])->assertOk()->json('result.structuredContent');
    }
}
