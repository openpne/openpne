<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTopic\TopicReadAccess;
use App\Jobs\SyncLinkCard;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\LinkCard;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

class EditGroupMessageTest extends TalkReactionTestCase
{
    private Group $talk;

    private Member $author;

    private Member $reader;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([SyncLinkCard::class]);
        Notification::fake();
        $this->talk = $this->group();
        $this->author = $this->memberOf($this->talk);
        $this->reader = $this->memberOf($this->talk);
    }

    public function test_the_author_rewrites_the_words_and_the_answer_carries_the_row_and_its_version(): void
    {
        $message = $this->said('helo');

        $response = $this->edit($message, "  hello\r\nthere ")->assertOk();

        $response->assertJsonPath('message.id', $message->getKey())
            ->assertJsonPath('message.body', "hello\nthere")
            ->assertJsonPath('message.canEdit', true)
            ->assertJsonPath('version', $this->seq($this->talk));
        $this->assertNotNull($response->json('message.editedAt'));
        $this->assertSame("hello\nthere", $message->fresh()?->body);
        Notification::assertNothingSent();
    }

    public function test_nobody_else_edits_it_not_even_who_may_delete_it(): void
    {
        $message = $this->said('mine');

        foreach ([$this->reader, $this->adminOf($this->talk), Member::factory()->create()] as $other) {
            $this->edit($message, 'theirs', by: $other)->assertNotFound();
            // Refused before validation, whose answer would tell that the message exists.
            $this->edit($message, '', by: $other)->assertNotFound();
            $this->get($this->url($message))->assertNotFound();
        }

        $this->assertSame('mine', $message->fresh()?->body);
    }

    public function test_an_author_who_left_the_group_may_no_longer_edit(): void
    {
        $message = $this->said('mine');
        GroupMember::query()->where('member_id', $this->author->getKey())->delete();

        $this->edit($message, 'still mine')->assertNotFound();
        $this->get($this->url($message))->assertNotFound();
    }

    public function test_another_groups_address_does_not_reach_the_message(): void
    {
        $message = $this->said('mine');
        $elsewhere = $this->group();
        GroupMember::factory()->create(['group_id' => $elsewhere->getKey(), 'member_id' => $this->author->getKey()]);

        $this->actingAs($this->author)
            ->postJson("/groups/{$elsewhere->getKey()}/talk/messages/{$message->getKey()}/edit", ['body' => 'no'])
            ->assertNotFound();
    }

    public function test_saving_it_unchanged_marks_nothing(): void
    {
        // An imported body may hold what every form drops.
        $message = $this->said("one\r\ntwo ");
        $plain = $this->said('same');

        $this->edit($message, "one\ntwo")->assertOk()->assertJsonPath('message.editedAt', null);
        $version = $this->seq($this->talk);
        $this->edit($plain, 'same')->assertOk()->assertJsonPath('message.editedAt', null);

        $this->assertSame($version, $this->seq($this->talk), 'an edit that changed nothing moved the version');
    }

    public function test_words_may_be_emptied_only_beside_an_attachment(): void
    {
        $bare = $this->said('words');
        $pictured = $this->said('words');
        GroupMessageImage::factory()->create(['group_message_id' => $pictured->getKey()]);

        $this->edit($bare, ' ')->assertStatus(422)->assertJsonValidationErrorFor('body');
        $this->edit($pictured, '')->assertOk()->assertJsonPath('message.body', '');

        $this->assertSame('', $pictured->fresh()?->body);
        $this->assertCount(1, $pictured->fresh()?->images ?? []);
    }

    public function test_an_open_screen_gets_the_new_words_and_so_do_the_answers_quoting_them(): void
    {
        $message = $this->said('old words');
        $answer = GroupMessage::factory()->create(['group_id' => $this->talk->getKey(), 'member_id' => $this->reader->getKey(), 'body' => 'yes', 'in_reply_to_id' => $message->getKey()]);
        $this->said('unrelated');
        $version = $this->actingAs($this->reader)->get("/groups/{$this->talk->getKey()}/talk")->viewData('page')['props']['reactionsVersion'];

        $this->edit($message, 'new words')->assertOk();

        $touched = collect($this->actingAs($this->reader)->getJson("/groups/{$this->talk->getKey()}/talk/messages?reactionsAfter={$version}")->assertOk()->json('touched'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$message->getKey(), $answer->getKey()], $touched->keys()->all());
        $this->assertSame('new words', $touched[$message->getKey()]['body']);
        $this->assertNotNull($touched[$message->getKey()]['editedAt']);
        $this->assertFalse($touched[$message->getKey()]['canEdit']);
        $this->assertStringContainsString('new words', json_encode($touched[$answer->getKey()]['inReplyTo'], JSON_THROW_ON_ERROR));
        $this->assertNull($touched[$answer->getKey()]['editedAt']);
    }

    public function test_a_mention_stays_after_a_rename_and_a_new_one_notifies_nobody(): void
    {
        $this->reader->update(['name' => 'Alice']);
        $bob = $this->memberOf($this->talk);
        $bob->update(['name' => 'Bob']);
        $message = $this->said('hi @Alice');
        $message->mentions()->create(['member_id' => $this->reader->getKey(), 'offset' => 3, 'length' => 6]);
        $this->reader->update(['name' => 'Alicia']);

        $this->edit($message, 'hello @Alice @Bob', [
            ['member_id' => $this->reader->getKey(), 'offset' => 6, 'length' => 6],
            ['member_id' => $bob->getKey(), 'offset' => 13, 'length' => 4],
        ])->assertOk()->assertJsonCount(2, 'message.mentions');

        Notification::assertNothingSent();
    }

    public function test_a_mention_edited_out_while_its_notification_waited_is_not_delivered(): void
    {
        $this->reader->update(['name' => 'Alice']);
        $message = $this->said('hi @Alice');
        $message->mentions()->create(['member_id' => $this->reader->getKey(), 'offset' => 3, 'length' => 6]);
        $waiting = new GroupTalkMentionedNotification($this->author, $message);
        $this->assertTrue($waiting->shouldSend($this->reader, 'mail'));

        $this->edit($message, 'hi everyone')->assertOk();

        $this->assertFalse($waiting->shouldSend($this->reader, 'mail'));
    }

    public function test_a_new_mention_meets_the_rules_of_today(): void
    {
        $outsider = Member::factory()->create(['name' => 'Eve']);
        $message = $this->said('hi');

        $this->edit($message, 'hi @Eve', [['member_id' => $outsider->getKey(), 'offset' => 3, 'length' => 4]])
            ->assertOk()->assertJsonPath('message.mentions', []);
    }

    public function test_the_card_goes_with_the_words_it_was_read_from(): void
    {
        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, true);
        $message = $this->said('https://example.com/a');
        $message->forceFill(['link_card_id' => LinkCard::factory()->create()->getKey()])->save();

        $this->edit($message, 'https://example.com/b')->assertOk()->assertJsonPath('message.linkCard', null);

        $this->assertNull(DB::table('group_messages')->where('id', $message->getKey())->value('link_card_id'));
        Queue::assertPushed(SyncLinkCard::class, 1);
    }

    public function test_modern_sends_the_edit_address_to_the_message(): void
    {
        $message = $this->said('mine');

        $this->actingAs($this->author)->get($this->url($message))
            ->assertRedirect(route('group.talk.show', ['group' => $this->talk, 'm' => $message->getKey()]));
    }

    public function test_classic_edits_on_a_page_and_shows_the_mark(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $this->reader->update(['name' => 'Alice']);
        $message = $this->said('hi @Alice');
        $message->mentions()->create(['member_id' => $this->reader->getKey(), 'offset' => 3, 'length' => 6]);
        $talk = route('group.talk.show', $this->talk);

        $this->actingAs($this->author)->get($talk)->assertOk()->assertSee($this->url($message))->assertDontSee('('.__('Edited').')');
        $this->get($this->url($message))->assertOk()->assertSee('hi @Alice')
            ->assertSee('name="mentions[0][member_id]" value="'.$this->reader->getKey().'"', false);

        $this->post($this->url($message), ['body' => ''])->assertRedirect($this->url($message))->assertSessionHasErrors('body');
        $this->post($this->url($message), ['body' => 'hey @Alice', 'mentions' => [['member_id' => $this->reader->getKey(), 'offset' => 4, 'length' => 6]]])
            ->assertRedirect(route('group.talk.show', ['group' => $this->talk, 'm' => $message->getKey()]));

        $this->assertSame(4, (int) $message->mentions()->sole()->offset);
        $this->actingAs($this->reader)->get($talk)->assertOk()->assertSee('('.__('Edited').')')->assertDontSee($this->url($message));
    }

    public function test_a_members_only_room_keeps_its_edit_to_members(): void
    {
        $private = $this->group(TopicReadAccess::MembersOnly);
        $message = GroupMessage::factory()->create(['group_id' => $private->getKey(), 'member_id' => $this->author->getKey(), 'body' => 'mine']);

        $this->actingAs($this->author)->postJson("/groups/{$private->getKey()}/talk/messages/{$message->getKey()}/edit", ['body' => 'no'])->assertNotFound();
    }

    private function said(string $body): GroupMessage
    {
        return GroupMessage::factory()->create(['group_id' => $this->talk->getKey(), 'member_id' => $this->author->getKey(), 'body' => $body]);
    }

    private function url(GroupMessage $message): string
    {
        return route('group.talk.edit', ['group' => $message->group_id, 'message' => $message]);
    }

    /** @param  list<array{member_id: int, offset: int, length: int}>  $mentions */
    private function edit(GroupMessage $message, string $body, array $mentions = [], ?Member $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->author)->postJson($this->url($message), ['body' => $body, 'mentions' => $mentions]);
    }
}
