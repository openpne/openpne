<?php

namespace Tests\Feature\Timeline\Classic;

use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TimelineReplyTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_renders_the_thread_and_reply_form(): void
    {
        $author = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        TimelinePost::factory()->replyTo($post)->create(['member_id' => $author->getKey(), 'body' => 'A reply here']);

        $response = $this->actingAs($author)->get("/timeline/{$post->getKey()}");

        $response->assertOk();
        $response->assertSee('A reply here');
        $response->assertSee(route('timeline.reply.store', $post), false);
    }

    public function test_a_viewer_can_post_a_reply(): void
    {
        [$author, $viewer] = Member::factory()->count(2)->create()->all();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->actingAs($viewer)
            ->post("/timeline/{$post->getKey()}/reply", ['body' => 'My reply'])
            ->assertRedirect("/timeline/{$post->getKey()}");

        $this->assertDatabaseHas('timeline_posts', [
            'member_id' => $viewer->getKey(),
            'in_reply_to_id' => $post->getKey(),
            'body' => 'My reply',
            'visibility' => Visibility::Members->value,
        ]);
    }

    public function test_reply_requires_viewing_the_post(): void
    {
        [$author, $viewer] = Member::factory()->count(2)->create()->all();
        $post = TimelinePost::factory()->private()->create(['member_id' => $author->getKey()]);

        $this->actingAs($viewer)->post("/timeline/{$post->getKey()}/reply", ['body' => 'sneaky'])->assertNotFound();
        $this->assertDatabaseCount('timeline_posts', 1);
    }

    public function test_reply_body_is_required_and_capped_at_140(): void
    {
        $author = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->actingAs($author)
            ->post("/timeline/{$post->getKey()}/reply", ['body' => str_repeat('あ', 141)])
            ->assertSessionHasErrors('body');

        $this->assertDatabaseCount('timeline_posts', 1);
    }

    public function test_a_failed_reply_keeps_the_draft_and_its_mention_rows(): void
    {
        // The reply form restores old('body') like the compose forms do; without it the flashed
        // mention rows would re-render against an empty body and be dropped as mismatched.
        $author = Member::factory()->create();
        $alice = Member::factory()->create(['name' => 'Alice']);
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        $body = str_repeat('x', 135).' @Alice'; // 142 code points: fails max:140, flashes the draft

        $this->actingAs($author)
            ->from(route('timeline.show', $post))
            ->post("/timeline/{$post->getKey()}/reply", [
                'body' => $body,
                'mentions' => [['member_id' => (string) $alice->getKey(), 'offset' => '136', 'length' => '6']],
            ])
            ->assertRedirect(route('timeline.show', $post));

        $this->actingAs($author)->get(route('timeline.show', $post))->assertOk()
            ->assertSee('>'.$body.'</textarea>', false)
            ->assertSee('name="mentions[0][member_id]" value="'.$alice->getKey().'"', false)
            ->assertSee('name="mentions[0][offset]" value="136"', false);
    }

    public function test_an_inline_reply_answers_with_the_row_to_insert(): void
    {
        [$author, $viewer] = Member::factory()->count(2)->create()->all();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $response = $this->actingAs($viewer)
            ->postJson("/timeline/{$post->getKey()}/reply", ['body' => 'Answered in place'])
            ->assertStatus(201)
            ->assertHeader('Cache-Control', 'no-store, private');

        $reply = TimelinePost::query()->where('in_reply_to_id', $post->getKey())->sole();
        $html = $response->json('html');
        $this->assertStringContainsString('<div class="timeline-post-comment" data-timeline-id="'.$reply->getKey().'"', $html);
        $this->assertStringContainsString('Answered in place', $html);
        // The row the fragment would have drawn, and nothing that only a page may ship.
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_a_refused_inline_reply_answers_with_the_validator_line(): void
    {
        $author = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->actingAs($author)
            ->postJson("/timeline/{$post->getKey()}/reply", ['body' => str_repeat('あ', 141)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('body');
        $this->actingAs($author)
            ->postJson("/timeline/{$post->getKey()}/reply", ['body' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('body');

        $this->assertDatabaseCount('timeline_posts', 1);
    }

    public function test_the_inline_reply_inherits_the_posting_rate_limit(): void
    {
        // Lower the per-member limit; keep the per-IP limb loose so the member cap is what trips.
        config(['openpne.throttle.posting' => 1, 'openpne.throttle.posting_ip' => 1000]);
        $author = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->actingAs($author)->postJson("/timeline/{$post->getKey()}/reply", ['body' => 'One'])->assertStatus(201);
        $this->actingAs($author)->postJson("/timeline/{$post->getKey()}/reply", ['body' => 'Two'])->assertStatus(429);
    }

    public function test_the_replies_fragment_serves_the_thread_uncached_and_bare(): void
    {
        $author = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        TimelinePost::factory()->replyTo($post)->create(['member_id' => $author->getKey(), 'body' => 'The earlier one']);

        $response = $this->actingAs($author)->get(route('timeline.replies', ['timelinePost' => $post, 'replies' => 'after-0']))->assertOk();

        $response->assertHeader('Cache-Control', 'no-store, private'); // Symfony normalizes the order
        // The script refuses anything that is not this: a session that expired answers with a page.
        $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        $response->assertSee('The earlier one');
        $response->assertSee('<div class="timeline-post-comment" data-timeline-id=', false);
        // Rows only: the resident scripts live on the page, and insertAdjacentHTML would not run
        // one that arrived here anyway.
        $response->assertDontSee('<script', false);
        $response->assertDontSee('data-timeline-lightbox', false); // the page's own dialog; a row's delete dialog travels with the row
        $response->assertDontSee('timeline-post-comment-form', false);
    }

    public function test_the_replies_fragment_is_a_window_only(): void
    {
        // The script of an older page asked for the whole list here; refused, its control is the link to the thread.
        $post = TimelinePost::factory()->create();

        $this->actingAs($post->member)->get(route('timeline.replies', $post))->assertNotFound();
    }

    public function test_a_json_delete_answers_ok_and_uncached(): void
    {
        $author = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey()]);
        $reply = TimelinePost::factory()->replyTo($post)->create(['member_id' => $author->getKey()]);

        $this->actingAs($author)->postJson(route('timeline.delete', $reply))
            ->assertOk()
            ->assertExactJson(['ok' => true])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseMissing('timeline_posts', ['id' => $reply->getKey()]);

        $stranger = Member::factory()->create();
        $this->actingAs($stranger)->postJson(route('timeline.delete', $post))->assertNotFound();
    }

    public function test_the_replies_fragment_is_gated_like_the_thread_page(): void
    {
        [$author, $stranger] = Member::factory()->count(2)->create()->all();
        $post = TimelinePost::factory()->private()->create(['member_id' => $author->getKey()]);

        $this->get(route('timeline.replies', ['timelinePost' => $post, 'replies' => 'after-0']))->assertRedirect('/login');
        $this->actingAs($stranger)->get(route('timeline.replies', ['timelinePost' => $post, 'replies' => 'after-0']))->assertNotFound();
        $this->actingAs($author)->get(route('timeline.replies', ['timelinePost' => $post, 'replies' => 'after-0']))->assertOk();
    }

    public function test_the_replies_fragment_answers_for_a_root_only(): void
    {
        // A reply's id would re-center to its root; answering there would say which thread it is on.
        $author = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        $reply = TimelinePost::factory()->replyTo($post)->create(['member_id' => $author->getKey()]);

        $this->actingAs($author)->get(route('timeline.replies', ['timelinePost' => $reply, 'replies' => 'after-0']))->assertNotFound();
        $this->actingAs($author)->get('/timeline/'.($post->getKey() + 1000).'/replies?replies=after-0')->assertNotFound();
    }

    public function test_reply_permalink_re_centers_to_the_thread_root(): void
    {
        // OpenPNE 3 opens the thread at the top-level post; a reply's permalink redirects there, to the reply.
        $author = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        $reply = TimelinePost::factory()->replyTo($post)->create(['member_id' => $author->getKey()]);

        $this->actingAs($author)->get("/timeline/{$reply->getKey()}")
            ->assertRedirect("/timeline/{$post->getKey()}?reply={$reply->getKey()}#timeline-{$reply->getKey()}");
    }

    public function test_author_deletes_their_reply_and_returns_to_the_thread(): void
    {
        [$author, $replier] = Member::factory()->count(2)->create()->all();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        $reply = TimelinePost::factory()->replyTo($post)->create(['member_id' => $replier->getKey()]);

        $this->actingAs($replier)
            ->post("/timeline/delete/{$reply->getKey()}")
            ->assertRedirect("/timeline/{$post->getKey()}");

        $this->assertDatabaseMissing('timeline_posts', ['id' => $reply->getKey()]);
        $this->assertDatabaseHas('timeline_posts', ['id' => $post->getKey()]);
    }

    public function test_non_author_cannot_delete_a_reply(): void
    {
        [$author, $replier, $other] = Member::factory()->count(3)->create()->all();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        $reply = TimelinePost::factory()->replyTo($post)->create(['member_id' => $replier->getKey()]);

        $this->actingAs($other)->post("/timeline/delete/{$reply->getKey()}")->assertNotFound();
        $this->assertDatabaseHas('timeline_posts', ['id' => $reply->getKey()]);
    }

    public function test_deleting_a_top_level_post_cascades_its_replies(): void
    {
        $author = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        $reply = TimelinePost::factory()->replyTo($post)->create(['member_id' => $author->getKey()]);

        $this->actingAs($author)
            ->post("/timeline/delete/{$post->getKey()}")
            ->assertRedirect(route('timeline.member', $author));

        $this->assertDatabaseMissing('timeline_posts', ['id' => $post->getKey()]);
        $this->assertDatabaseMissing('timeline_posts', ['id' => $reply->getKey()]);
    }
}
