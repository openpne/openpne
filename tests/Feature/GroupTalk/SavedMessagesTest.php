<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\SavedMessages;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

class SavedMessagesTest extends TalkTestCase
{
    public function test_a_member_puts_a_message_aside_and_only_they_see_it(): void
    {
        $group = $this->group();
        $message = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'body' => "At nine,\nat the gate"]);
        [$saver, $other] = [$this->memberOf($group), $this->memberOf($group)];
        $url = $this->saveUrl($group, $message);

        $this->actingAs($saver)->postJson($url)->assertOk();
        $this->actingAs($saver)->postJson($url)->assertOk();
        $this->assertDatabaseCount('group_message_saves', 1);

        $this->assertSame([$message->getKey()], $this->listed($saver));
        $this->assertSame([], $this->listed($other));
        $this->actingAs($saver)->get('/groups/saved')->assertInertia(fn ($page) => $page->component('group/saved')
            ->where('messages.data.0.excerpt', 'At nine, at the gate')
            ->where('messages.data.0.group.name', $group->name));
        $this->assertSame([true, false], [$this->flagged($saver, $group), $this->flagged($other, $group)]);

        $this->actingAs($saver)->postJson("{$url}/delete")->assertOk();
        $this->assertSame([], $this->listed($saver));
        $this->assertFalse($this->flagged($saver, $group));
    }

    public function test_what_was_put_aside_is_out_of_sight_while_the_talk_is(): void
    {
        $group = $this->group(TopicReadAccess::Everyone);
        $message = GroupMessage::factory()->create(['group_id' => $group->getKey()]);
        $outsider = Member::factory()->create();
        $this->actingAs($outsider)->postJson($this->saveUrl($group, $message))->assertOk();
        $this->assertSame([$message->getKey()], $this->listed($outsider));

        $group->forceFill(['topic_read_access' => TopicReadAccess::MembersOnly])->save();
        $this->assertSame([], $this->listed($outsider));
        $this->actingAs($outsider)->postJson($this->saveUrl($group, $message))->assertNotFound();

        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $outsider->getKey()]);
        $this->assertSame([$message->getKey()], $this->listed($outsider->fresh()));
    }

    public function test_the_message_must_belong_to_the_group_in_the_address(): void
    {
        [$group, $elsewhere] = [$this->group(), $this->group()];
        $message = GroupMessage::factory()->create(['group_id' => $elsewhere->getKey()]);

        $this->actingAs($this->memberOf($group))->postJson($this->saveUrl($group, $message))->assertNotFound();
        $this->assertDatabaseCount('group_message_saves', 0);
    }

    public function test_the_last_put_aside_comes_first_and_a_deleted_one_goes(): void
    {
        $group = $this->group();
        $saver = $this->memberOf($group);
        [$first, $second, $gone] = GroupMessage::factory()->count(3)->create(['group_id' => $group->getKey()])->all();
        foreach ([$second, $gone, $first] as $message) {
            $this->actingAs($saver)->postJson($this->saveUrl($group, $message))->assertOk();
        }

        $gone->delete();

        $this->assertSame([$first->getKey(), $second->getKey()], $this->listed($saver));
        $saver->delete();
        $this->assertDatabaseCount('group_message_saves', 0);
    }

    public function test_taking_messages_out_moves_none_past_the_reader(): void
    {
        $group = $this->group();
        $saver = $this->memberOf($group);
        $messages = GroupMessage::factory()->count(SavedMessages::PER_PAGE + 5)->create(['group_id' => $group->getKey()]);
        DB::table('group_message_saves')->insert($messages->map(fn (GroupMessage $message): array => ['member_id' => $saver->getKey(), 'group_message_id' => $message->getKey(), 'created_at' => now()])->all());
        $newestFirst = $messages->reverse()->map(fn (GroupMessage $message): int => (int) $message->getKey())->values()->all();

        $first = $this->actingAs($saver)->get('/groups/saved')->assertOk();
        $this->assertSame(array_slice($newestFirst, 0, SavedMessages::PER_PAGE), array_column($first->inertiaProps('messages.data'), 'id'));
        $next = $first->viewData('page')['scrollProps']['messages']['nextPage'];
        foreach ($messages->reverse()->take(3) as $message) {
            $this->postJson($this->saveUrl($group, $message).'/delete')->assertOk();
        }

        $second = $this->get("/groups/saved?before={$next}")->assertOk();
        $this->assertSame(array_slice($newestFirst, SavedMessages::PER_PAGE), array_column($second->inertiaProps('messages.data'), 'id'));
        $this->assertNull($second->viewData('page')['scrollProps']['messages']['nextPage']);
    }

    public function test_a_press_is_stamped_after_the_page_it_was_made_on(): void
    {
        $group = $this->group();
        $saver = $this->memberOf($group);
        $message = GroupMessage::factory()->create(['group_id' => $group->getKey()]);

        $talk = $this->actingAs($saver)->get("/groups/{$group->getKey()}/talk")->inertiaProps('savedAsOf');
        $press = $this->postJson($this->saveUrl($group, $message))->json('at');
        $list = $this->get('/groups/saved')->inertiaProps('savedAsOf');

        $this->assertTrue($talk <= $press && $press <= $list, "{$talk}, {$press}, {$list}");
    }

    public function test_the_list_costs_no_query_per_message(): void
    {
        $saver = Member::factory()->create();
        $cost = function (int $more) use ($saver): int {
            foreach (range(1, $more) as $ignored) {
                $group = $this->group();
                GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $saver->getKey()]);
                $message = GroupMessage::factory()->create(['group_id' => $group->getKey()]);
                DB::table('group_message_saves')->insert(['member_id' => $saver->getKey(), 'group_message_id' => $message->getKey(), 'created_at' => now()]);
            }

            return $this->countApplicationQueries(fn () => $this->actingAs($saver->fresh())->get('/groups/saved')->assertOk());
        };

        $cost(1);
        $few = $cost(2);
        $this->assertSame($few, $cost(8));
    }

    public function test_classic_which_has_no_such_list_leads_to_the_groups(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);

        $this->actingAs(Member::factory()->create())->get('/groups/saved')->assertRedirect('/groups/mine');
    }

    private function saveUrl(Group $group, GroupMessage $message): string
    {
        return "/groups/{$group->getKey()}/talk/messages/{$message->getKey()}/save";
    }

    /** @return list<int> */
    private function listed(Member $member): array
    {
        return array_column($this->actingAs($member)->get('/groups/saved')->assertOk()->inertiaProps('messages.data'), 'id');
    }

    private function flagged(Member $member, Group $group): bool
    {
        return $this->actingAs($member)->getJson("/groups/{$group->getKey()}/talk/messages")->assertOk()->json('messages.0.saved');
    }
}
