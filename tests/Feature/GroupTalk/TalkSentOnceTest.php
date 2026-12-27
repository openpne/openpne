<?php

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupMessageSend;
use App\Models\Member;

/** docs/internals/group-talk.md, "Sent once". */
class TalkSentOnceTest extends TalkTestCase
{
    public function test_a_message_sent_again_under_its_key_is_written_once_and_answered_with_the_first(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);
        $sent = ['body' => 'on my way', 'send_key' => bin2hex(random_bytes(16))];

        $first = $this->actingAs($member)->postJson("/groups/{$group->getKey()}/talk", $sent)->assertCreated();
        $again = $this->postJson("/groups/{$group->getKey()}/talk", $sent)->assertSuccessful();

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, GroupMessage::query()->count());
    }

    public function test_the_same_key_of_another_member_is_another_message(): void
    {
        $group = $this->group();
        $key = bin2hex(random_bytes(16));

        $this->actingAs($this->memberOf($group))->postJson("/groups/{$group->getKey()}/talk", ['body' => 'one', 'send_key' => $key])->assertCreated();
        $this->actingAs($this->memberOf($group))->postJson("/groups/{$group->getKey()}/talk", ['body' => 'two', 'send_key' => $key])->assertCreated();

        $this->assertSame(['one', 'two'], GroupMessage::query()->orderBy('id')->pluck('body')->all());
    }

    public function test_a_message_deleted_since_does_not_come_back(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);
        $sent = ['body' => 'never mind', 'send_key' => bin2hex(random_bytes(16))];
        $this->actingAs($member)->postJson("/groups/{$group->getKey()}/talk", $sent)->assertCreated();
        GroupMessage::query()->sole()->delete();

        $this->postJson("/groups/{$group->getKey()}/talk", $sent)->assertNoContent();

        $this->assertSame(0, GroupMessage::query()->count());
    }

    public function test_one_who_left_after_a_lost_answer_is_told_it_was_written_and_nothing_else(): void
    {
        $group = $this->group(TopicReadAccess::MembersOnly);
        $member = $this->memberOf($group);
        $sent = ['body' => 'goodbye', 'send_key' => bin2hex(random_bytes(16))];
        $this->actingAs($member)->postJson("/groups/{$group->getKey()}/talk", $sent)->assertCreated();
        GroupMember::query()->where('member_id', $member->getKey())->delete();

        $this->postJson("/groups/{$group->getKey()}/talk", $sent)->assertNoContent();
        $this->postJson("/groups/{$group->getKey()}/talk", ['send_key' => bin2hex(random_bytes(16))] + $sent)->assertNotFound();
    }

    public function test_a_refused_message_leaves_its_key_free(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);
        $sent = ['body' => 'yes', 'send_key' => bin2hex(random_bytes(16))];

        $this->actingAs($member)->postJson("/groups/{$group->getKey()}/talk", ['reply_to_message_id' => 999] + $sent)->assertUnprocessable();
        $this->postJson("/groups/{$group->getKey()}/talk", $sent)->assertCreated();
    }

    public function test_old_keys_are_pruned(): void
    {
        $member = Member::factory()->create();
        foreach ([GroupMessageSend::KEPT_DAYS - 1, GroupMessageSend::KEPT_DAYS + 1] as $days) {
            $this->travel(-$days)->days();
            GroupMessageSend::create(['member_id' => $member->getKey(), 'send_key' => bin2hex(random_bytes(16))]);
            $this->travelBack();
        }

        $this->artisan('model:prune', ['--model' => [GroupMessageSend::class]]);

        $this->assertSame(1, GroupMessageSend::query()->count());
    }

    public function test_an_odd_key_is_refused(): void
    {
        $group = $this->group();
        $this->actingAs($this->memberOf($group));

        foreach (['', 'ABCDEF0123456789ABCDEF0123456789', ['x'], str_repeat('a', 33)] as $key) {
            $this->postJson("/groups/{$group->getKey()}/talk", ['body' => 'hi', 'send_key' => $key])->assertJsonValidationErrorFor('send_key');
        }
    }
}
