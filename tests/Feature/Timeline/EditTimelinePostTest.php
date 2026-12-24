<?php

declare(strict_types=1);

namespace Tests\Feature\Timeline;

use App\Features\Timeline\ReplyWindow;
use App\Jobs\SyncLinkCard;
use App\Models\LinkCard;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\Timeline\TimelineMentionedNotification;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EditTimelinePostTest extends TestCase
{
    use RefreshDatabase;

    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        Queue::fake([SyncLinkCard::class]);
        Notification::fake();
        $this->author = Member::factory()->create();
    }

    public function test_the_author_rewrites_a_post_and_its_tags_follow(): void
    {
        $post = $this->posted('helo #old');
        $post->tags()->create(['tag' => 'old', 'offset' => 5, 'length' => 4]);

        $response = $this->edit($post, 'hello #new')->assertOk()
            ->assertJsonPath('post.body', 'hello #new')
            ->assertJsonPath('post.canEdit', true);

        $this->assertNotNull($response->json('post.editedAt'));
        $this->assertSame(['new'], $post->tags()->pluck('tag')->all());
        $this->assertSame(Visibility::Members, $post->fresh()?->visibility);
        Notification::assertNothingSent();
    }

    public function test_a_reply_is_edited_under_somebody_elses_post(): void
    {
        $root = TimelinePost::factory()->create(['visibility' => Visibility::Members]);
        $reply = TimelinePost::factory()->replyTo($root)->create(['member_id' => $this->author->getKey(), 'body' => 'helo']);

        $this->edit($reply, 'hello')->assertOk();

        $this->assertSame('hello', $reply->fresh()?->body);
        $this->assertSame($root->getKey(), $reply->fresh()?->in_reply_to_id);
        $this->edit($root, 'not mine')->assertNotFound();
    }

    public function test_nobody_else_edits_it_an_administrator_included(): void
    {
        $post = $this->posted('mine');

        foreach ([Member::factory()->create(), Member::factory()->administrator()->create()] as $other) {
            $this->edit($post, 'theirs', by: $other)->assertNotFound();
            $this->edit($post, '', by: $other)->assertNotFound();
            $this->get(route('timeline.edit', $post))->assertNotFound();
        }

        $this->assertSame('mine', $post->fresh()?->body);
    }

    public function test_the_posting_switch_stops_editing_too(): void
    {
        $post = $this->posted('mine');
        $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, false);

        $this->edit($post, 'changed')->assertNotFound();
        $this->get(route('timeline.edit', $post))->assertNotFound();
        $this->get(route('timeline.show', $post))->assertInertia(fn ($page) => $page->where('post.canEdit', false)->where('post.canDelete', true));
    }

    public function test_a_reply_whose_thread_closed_to_its_author_is_out_of_reach(): void
    {
        $root = TimelinePost::factory()->create(['visibility' => Visibility::Private]);
        $reply = TimelinePost::factory()->replyTo($root)->create(['member_id' => $this->author->getKey(), 'body' => 'mine']);

        $this->edit($reply, 'changed')->assertNotFound();
    }

    public function test_saving_it_unchanged_marks_nothing(): void
    {
        $post = $this->posted("one\r\ntwo ");

        $this->edit($post, "one\ntwo")->assertOk()->assertJsonPath('post.editedAt', null);
    }

    public function test_the_words_keep_the_limits_of_a_new_post(): void
    {
        $post = $this->posted('mine');

        $this->edit($post, str_repeat('a', 141))->assertStatus(422);
        $this->edit($post, ' ')->assertStatus(422);
        $this->edit($post, str_repeat('a', 140))->assertOk();
    }

    public function test_a_mention_stays_after_a_rename_and_a_new_one_notifies_nobody(): void
    {
        $alice = Member::factory()->create(['name' => 'Alicia']);
        $bob = Member::factory()->create(['name' => 'Bob']);
        $post = $this->posted('hi @Alice');
        $post->mentions()->create(['member_id' => $alice->getKey(), 'offset' => 3, 'length' => 6]);

        $this->edit($post, 'hello @Alice @Bob @Alice!', [
            ['member_id' => $alice->getKey(), 'offset' => 6, 'length' => 6],
            ['member_id' => $bob->getKey(), 'offset' => 13, 'length' => 4],
        ])->assertOk()->assertJsonCount(2, 'post.mentions');

        // Text alone never makes a mention, and one the edit left out is gone.
        $this->edit($post, 'hello @Alice @Bob')->assertOk()->assertJsonPath('post.mentions', []);
        Notification::assertNothingSent();
    }

    public function test_a_mention_edited_out_while_its_notification_waited_is_not_delivered(): void
    {
        $alice = Member::factory()->create(['name' => 'Alice']);
        $post = $this->posted('hi @Alice');
        $post->mentions()->create(['member_id' => $alice->getKey(), 'offset' => 3, 'length' => 6]);
        $waiting = new TimelineMentionedNotification($this->author, $post);
        $this->assertTrue($waiting->shouldSend($alice, 'mail'));

        $this->edit($post, 'hi everyone')->assertOk();

        $this->assertFalse($waiting->shouldSend($alice, 'mail'));
    }

    public function test_the_card_goes_with_the_words_it_was_read_from(): void
    {
        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, true);
        $post = $this->posted('https://example.com/a');
        $post->forceFill(['link_card_id' => LinkCard::factory()->create()->getKey()])->save();

        $this->edit($post, 'https://example.com/b')->assertOk()->assertJsonPath('post.linkCard', null);

        $this->assertNull($post->fresh()?->link_card_id);
        Queue::assertPushed(SyncLinkCard::class, 1);
    }

    public function test_search_finds_the_new_words_and_not_the_old(): void
    {
        $post = $this->posted('aardvark');
        $this->edit($post, 'buffalo')->assertOk();

        $found = fn (string $word): array => array_column($this->get(route('search.show', ['kind' => 'timeline', 'keyword' => $word]))->assertOk()->viewData('page')['props']['entries']['data'] ?? [], 'id');
        $this->assertSame([$post->getKey()], $found('buffalo'));
        $this->assertSame([], $found('aardvark'));
    }

    public function test_modern_sends_the_edit_address_to_the_thread(): void
    {
        $post = $this->posted('mine');

        $this->actingAs($this->author)->get(route('timeline.edit', $post))->assertRedirect(route('timeline.show', $post));
    }

    public function test_classic_edits_on_a_page_and_shows_the_mark(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $post = $this->posted('mine');
        $reply = TimelinePost::factory()->replyTo($post)->create(['member_id' => $this->author->getKey(), 'body' => 'also mine']);
        $edit = route('timeline.edit', $post);

        $this->actingAs($this->author)->get(route('timeline.show', $post))->assertOk()
            ->assertSee('"'.$edit.'"', false)->assertSee('"'.route('timeline.edit', $reply).'"', false)->assertDontSee('('.__('Edited').')');
        $this->get($edit)->assertOk()->assertSee('mine');

        $this->get(route('timeline.edit', $reply))->assertSee('href="'.ReplyWindow::address($reply).'"', false);
        $this->get($edit)->assertOk();
        $this->post(route('timeline.update', $post), ['body' => ''])->assertRedirect($edit)->assertSessionHasErrors('body');
        $this->post(route('timeline.update', $reply), ['body' => 'mine as well'])->assertRedirect(ReplyWindow::address($reply));
        $this->assertSame(1, substr_count((string) $this->get(route('timeline.show', $post))->getContent(), __('Saved.')));

        $this->actingAs(Member::factory()->create())->get(route('timeline.show', $post))->assertOk()
            ->assertSee('mine as well')->assertSee('('.__('Edited').')')->assertDontSee($edit);
    }

    private function posted(string $body): TimelinePost
    {
        return TimelinePost::factory()->create(['member_id' => $this->author->getKey(), 'visibility' => Visibility::Members, 'body' => $body]);
    }

    /** @param  list<array{member_id: int, offset: int, length: int}>  $mentions */
    private function edit(TimelinePost $post, string $body, array $mentions = [], ?Member $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->author)->postJson(route('timeline.update', $post), ['body' => $body, 'mentions' => $mentions]);
    }
}
