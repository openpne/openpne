<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\McpAbilities;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ShapesAudience;

/** From what a person says, a name, a month, "what we said about it", to the id the other tools take. */
class FindingToolsTest extends McpTestCase
{
    use ShapesAudience;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::FeatureFriendEnabled, true);
        $this->setSnsSetting(SnsSettingKey::FeatureDirectMessageEnabled, true);
    }

    public function test_a_member_is_found_by_a_part_of_the_name(): void
    {
        $viewer = Member::factory()->create(['name' => '山本花']);
        $taro = Member::factory()->create(['name' => '田中太郎']);
        $ichiro = Member::factory()->create(['name' => '田中一郎']);
        $this->befriend($viewer, $taro);

        $answer = $this->answer($viewer, 'list-members', ['name' => ' 田中 ']);

        $this->assertSame([[$ichiro->id, false], [$taro->id, true]], array_map(fn (array $row): array => [$row['memberId'], $row['isFriend']], $answer['members']));
        $this->assertSame([2, false, null], [$answer['total'], $answer['hasMore'], $answer['members'][0]['role']]);
        $this->assertStringContainsString('ask the person you act for whom they mean', $answer['note']);
        $this->assertNull($this->answer($viewer, 'list-members', ['name' => '田中太'])['note']);
        $this->assertNull($this->answer($viewer, 'list-members')['note']);
        // The whole name of one of them, and the caller themselves, leave nobody to ask about.
        $this->assertNull($this->answer($taro, 'list-members', ['name' => '田中'])['note']);
        Member::factory()->create(['name' => '田中太郎丸']);
        $this->assertNull($this->answer($viewer, 'list-members', ['name' => '田中太郎'])['note']);
        $this->assertSame([$taro->id], $this->ids($viewer, ['name' => '田中', 'friends' => true]));
        $this->assertCount(4, $this->ids($viewer, []));
    }

    public function test_who_blocks_the_caller_is_not_found_and_their_friends_are_not_told(): void
    {
        [$viewer, $blocker] = Member::factory()->count(2)->create();
        $this->befriend($blocker, Member::factory()->create());
        $this->block($blocker, $viewer);

        $this->assertNotContains($blocker->id, $this->ids($viewer, []));
        $this->assertTrue($this->refuses($viewer, 'list-members', ['friends_of' => $blocker->id]));
        $this->assertTrue($this->refuses($viewer, 'list-member-diaries', ['member_id' => $blocker->id]));
        $this->assertTrue($this->refuses($viewer, 'list-groups', ['member_id' => $blocker->id]));
    }

    public function test_the_members_of_a_group_come_with_what_they_are_there(): void
    {
        $group = $this->group(TopicReadAccess::MembersOnly);
        $plain = $this->memberOf($group);
        $admin = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $admin->id, 'role' => GroupRole::Admin]);
        $viewer = Member::factory()->create();

        $members = $this->answer($viewer, 'list-members', ['group_id' => $group->id])['members'];

        $this->assertSame([[$admin->id, 'admin'], [$plain->id, 'member']], array_map(fn (array $row): array => [$row['memberId'], $row['role']], $members));
        $this->assertTrue($this->refuses($viewer, 'list-members', ['group_id' => $group->id + 1]));
        $this->assertTrue($this->refuses($viewer, 'list-members', ['group_id' => $group->id, 'friends' => true]));
    }

    public function test_the_members_come_page_by_page(): void
    {
        $viewer = Member::factory()->create();
        Member::factory()->count(50)->create();
        [$first, $second] = [$this->answer($viewer, 'list-members'), $this->answer($viewer, 'list-members', ['page' => 2])];

        $this->assertSame([50, 51, true], [count($first['members']), $first['total'], $first['hasMore']]);
        $this->assertSame([[$viewer->id], false], [array_column($second['members'], 'memberId'), $second['hasMore']]);
    }

    public function test_a_site_without_friends_offers_none(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureFriendEnabled, false);
        $viewer = Member::factory()->create();
        Member::factory()->create();

        $this->assertNull($this->answer($viewer, 'list-members')['members'][0]['isFriend']);
        $this->assertTrue($this->refuses($viewer, 'list-members', ['friends' => true]));
        $this->assertTrue($this->refuses($viewer, 'list-member-diaries', ['friends' => true]));
        $this->assertNull($this->answer($viewer, 'read-member-profile', ['member_id' => Member::query()->max('id')])['member']['friendStatus']);
    }

    public function test_ones_own_diaries_of_a_month_come_with_the_private_ones(): void
    {
        $member = Member::factory()->create();
        $november = $this->diary($member, '2026-11-30 23:59:59', Visibility::Private);
        $december = $this->diary($member, '2026-12-01 00:00:00', Visibility::Friends);
        $this->diary(Member::factory()->create(), '2026-11-15 12:00:00', Visibility::Members);

        $this->assertSame([$november->id], $this->diaries($member, ['month' => '2026-11']));
        $this->assertSame([$december->id, $november->id], $this->diaries($member));
        $this->assertSame([$november->id], $this->diaries($member, ['keyword' => '2026-11-30']));
        $this->assertSame([$december->id, $november->id], $this->diaries($member, ['month' => '', 'keyword' => '', 'before' => null]));
        $this->assertTrue($this->refuses($member, 'list-member-diaries', ['month' => '2026-13']));
        $this->assertTrue($this->refuses($member, 'list-member-diaries', ['before' => 'x']));
    }

    public function test_anothers_diaries_are_those_the_caller_may_read(): void
    {
        [$viewer, $friend, $other] = Member::factory()->count(3)->create();
        $this->befriend($viewer, $friend);
        $ofFriend = $this->diary($friend, '2026-12-02 00:00:00', Visibility::Friends);
        $this->diary($friend, '2026-12-03 00:00:00', Visibility::Private);
        $this->diary($other, '2026-12-04 00:00:00', Visibility::Friends);
        $open = $this->diary($other, '2026-12-05 00:00:00', Visibility::Members);

        $this->assertSame([$ofFriend->id], $this->diaries($viewer, ['member_id' => $friend->id]));
        $this->assertSame([$open->id], $this->diaries($viewer, ['member_id' => $other->id]));
        $this->assertSame([$ofFriend->id], $this->diaries($viewer, ['friends' => true]));
    }

    public function test_a_long_list_of_diaries_is_walked_by_its_cursor(): void
    {
        $member = Member::factory()->create();
        Diary::factory()->count(21)->create(['member_id' => $member->id]);

        $first = $this->answer($member, 'list-member-diaries');
        $second = $this->answer($member, 'list-member-diaries', ['before' => $first['olderCursor']]);

        $this->assertTrue($first['hasOlder']);
        $this->assertFalse($second['hasOlder']);
        $this->assertCount(21, array_unique([...array_column($first['diaries'], 'diaryId'), ...array_column($second['diaries'], 'diaryId')]));
    }

    public function test_an_excerpt_says_whether_it_is_the_whole_text(): void
    {
        $member = Member::factory()->create();
        foreach ([BodyFormat::Plain, BodyFormat::Markdown] as $format) {
            Diary::factory()->create(['member_id' => $member->id, 'format' => $format, 'body' => str_repeat('山', 54)]);
            Diary::factory()->create(['member_id' => $member->id, 'format' => $format, 'body' => str_repeat('山', 55)]);
            Diary::factory()->create(['member_id' => $member->id, 'format' => $format, 'body' => "短い。\n\n二行目。"]);
        }

        Diary::factory()->create(['member_id' => $member->id, 'format' => BodyFormat::Markdown, 'body' => '申込は[こちら](https://example.com/form)から']);

        $this->assertSame([false, true, false, true, true, false, true], array_column($this->answer($member, 'list-member-diaries')['diaries'], 'excerptIsWhole'));
    }

    public function test_a_group_reads_whole(): void
    {
        $group = Group::factory()->create(['description' => str_repeat('山', 300), 'topic_read_access' => TopicReadAccess::MembersOnly, 'register_policy' => JoinPolicy::Approval]);
        $admin = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $admin->id, 'role' => GroupRole::Admin]);
        $viewer = Member::factory()->create();
        DB::table('group_join_requests')->insert(['group_id' => $group->id, 'member_id' => $viewer->id, 'created_at' => now()]);

        $answer = $this->answer($viewer, 'read-group', ['group_id' => $group->id]);

        $this->assertSame([str_repeat('山', 300), 1, $admin->id, 'approval', false, true, false],
            [$answer['description'], $answer['memberCount'], $answer['admin']['memberId'], $answer['joining'], $answer['joined'], $answer['askedToJoin'], $answer['readable']['talk']]);
        $this->assertTrue($this->answer($admin, 'read-group', ['group_id' => $group->id])['readable']['talk']);
        $this->assertTrue($this->refuses($viewer, 'read-group', ['group_id' => $group->id + 1]));
    }

    public function test_the_groups_of_another_member_are_listed(): void
    {
        $theirs = $this->group();
        $this->group();
        $member = $this->memberOf($theirs);

        $groups = $this->answer(Member::factory()->create(), 'list-groups', ['member_id' => $member->id])['groups'];

        $this->assertSame([[$theirs->id, 1, false]], array_map(fn (array $row): array => [$row['groupId'], $row['memberCount'], $row['joined']], $groups));
    }

    public function test_talk_opens_around_a_message(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);
        $ids = array_map(fn (int $i): int => $this->say($group, $member, "No. {$i}")->id, range(1, 80));

        $page = $this->answer($member, 'read-talk-messages', ['group_id' => $group->id, 'mode' => 'around', 'message_id' => $ids[19]]);

        $this->assertSame(array_slice($ids, 10, 60), array_column($page['messages'], 'id'));
        $this->assertSame($page, $this->answer($member, 'read-talk-messages', ['group_id' => $group->id, 'message_id' => $ids[19]]));
        $this->assertTrue($this->refuses($member, 'read-talk-messages', ['group_id' => $group->id, 'mode' => 'latest', 'message_id' => $ids[19]]));
        $elsewhere = $this->say($this->group(), $member, 'Elsewhere');
        $this->assertTrue($this->refuses($member, 'read-talk-messages', ['group_id' => $group->id, 'mode' => 'around', 'message_id' => $elsewhere->id]));
        $this->assertTrue($this->refuses($member, 'read-talk-messages', ['group_id' => $group->id, 'mode' => 'around']));

        $day = fn (string $day): array => ['group_id' => $group->id, 'day' => $day];
        $first = GroupMessage::query()->whereBelongsTo($group)->orderBy('created_at')->orderBy('id')->firstOrFail();
        $this->assertContains((int) $first->getKey(), array_column($this->answer($member, 'read-talk-messages', $day('2000-01-01'))['messages'], 'id'));
        $this->assertSame($page, $this->answer($member, 'read-talk-messages', $day('') + ['mode' => 'around', 'message_id' => $ids[19]]));
        $this->assertSame($this->answer($member, 'read-talk-messages', ['group_id' => $group->id]), $this->answer($member, 'read-talk-messages', $day('')));
        $empty = $this->group();
        $this->assertSame([], $this->answer($member, 'read-talk-messages', ['group_id' => $empty->id, 'day' => '2000-01-01'])['messages']);
        $this->assertTrue($this->refuses($member, 'read-talk-messages', $day('2000-02-30')));
        $this->assertTrue($this->refuses($member, 'read-talk-messages', $day('2000-01-01') + ['message_id' => $ids[19]]));
        $this->assertTrue($this->refuses($member, 'read-talk-messages', $day('2000-01-01') + ['mode' => 'latest']));
    }

    public function test_a_conversation_opens_around_a_message_of_it_alone(): void
    {
        [$viewer, $other, $third] = Member::factory()->count(3)->create();
        $ids = array_map(fn (): int => $this->write($other, $viewer)->id, range(1, 15));
        $elsewhere = $this->write($third, $viewer);

        $page = $this->answer($viewer, 'read-direct-messages', ['member_id' => $other->id, 'mode' => 'around', 'message_id' => $ids[11]]);

        $this->assertSame(array_slice($ids, 2), array_column($page['messages'], 'id'));
        $this->assertTrue($this->refuses($viewer, 'read-direct-messages', ['member_id' => $other->id, 'mode' => 'around', 'message_id' => $elsewhere->id]));
    }

    public function test_an_older_connection_is_not_given_the_new_lists(): void
    {
        $token = $this->token(Member::factory()->create(), [McpAbilities::READ, McpAbilities::WRITE]);
        $names = array_column($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$token])->assertOk()->json('result.tools'), 'name');

        $this->assertSame([], array_values(array_intersect(['list-members', 'list-member-diaries', 'read-group'], $names)));
        $this->assertContains('read-member-profile', $names);
    }

    private function diary(Member $author, string $at, Visibility $visibility): Diary
    {
        return Diary::factory()->create(['member_id' => $author->id, 'title' => "On {$at}", 'visibility' => $visibility, 'created_at' => $at]);
    }

    private function write(Member $from, Member $to): DirectMessage
    {
        $message = DirectMessage::factory()->create(['sender_id' => $from->id]);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->id, 'recipient_id' => $to->id]);

        return $message;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<int>
     */
    private function ids(Member $member, array $arguments): array
    {
        return array_column($this->answer($member, 'list-members', $arguments)['members'], 'memberId');
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<int>
     */
    private function diaries(Member $member, array $arguments = []): array
    {
        return array_column($this->answer($member, 'list-member-diaries', $arguments)['diaries'], 'diaryId');
    }

    /** @param  array<string, mixed>  $arguments */
    private function refuses(Member $member, string $tool, array $arguments): bool
    {
        return (bool) $this->ask($member, $tool, $arguments)['isError'];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function answer(Member $member, string $tool, array $arguments = []): array
    {
        $result = $this->ask($member, $tool, $arguments);
        $this->assertFalse($result['isError'], json_encode($result['content'], JSON_UNESCAPED_UNICODE));

        return $result['structuredContent'];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function ask(Member $member, string $tool, array $arguments): array
    {
        // The guard keeps whoever the last call was made for.
        $this->app['auth']->forgetGuards();

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments],
        ], ['Authorization' => 'Bearer '.$this->token($member)])->assertOk()->json('result');
    }
}
