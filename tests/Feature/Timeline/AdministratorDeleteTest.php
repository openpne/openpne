<?php

namespace Tests\Feature\Timeline;

use App\Models\Gadget;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Services\GadgetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdministratorDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const NOTICE = 'As an administrator, you are deleting what ';

    private function modern(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
    }

    public function test_an_administrator_deletes_another_members_post_and_lands_on_its_authors_timeline(): void
    {
        $administrator = Member::factory()->administrator()->create();
        $post = TimelinePost::factory()->create();
        $reply = TimelinePost::factory()->replyTo($post)->create();

        $this->actingAs($administrator)->post(route('timeline.delete', $post))
            ->assertRedirect(route('timeline.member', $post->member));

        $this->assertDatabaseMissing('timeline_posts', ['id' => $post->getKey()]);
        $this->assertDatabaseMissing('timeline_posts', ['id' => $reply->getKey()]);
    }

    public function test_an_administrator_deletes_a_reply_and_leaves_its_thread(): void
    {
        $administrator = Member::factory()->administrator()->create();
        $post = TimelinePost::factory()->create();
        $reply = TimelinePost::factory()->replyTo($post)->create();

        $this->actingAs($administrator)->postJson(route('timeline.delete', $reply))->assertOk();

        $this->assertDatabaseMissing('timeline_posts', ['id' => $reply->getKey()]);
        $this->assertDatabaseHas('timeline_posts', ['id' => $post->getKey()]);
    }

    public function test_the_role_opens_no_post_the_administrator_cannot_read(): void
    {
        $administrator = Member::factory()->administrator()->create();
        $blocker = Member::factory()->create();
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $administrator->getKey(), 'created_at' => now()]);
        $private = TimelinePost::factory()->private()->create();
        $closed = [
            $private,
            TimelinePost::factory()->replyTo($private)->create(),
            TimelinePost::factory()->friends()->create(),
            TimelinePost::factory()->create(['member_id' => $blocker->getKey()]),
        ];

        foreach ($closed as $post) {
            $this->actingAs($administrator)->get(route('timeline.delete.show', $post))->assertNotFound();
            $this->actingAs($administrator)->post(route('timeline.delete', $post))->assertNotFound();
            $this->assertDatabaseHas('timeline_posts', ['id' => $post->getKey()]);
        }
    }

    public function test_the_authors_own_private_post_is_still_theirs_to_delete(): void
    {
        $administrator = Member::factory()->administrator()->create();
        $post = TimelinePost::factory()->private()->create(['member_id' => $administrator->getKey()]);

        $this->actingAs($administrator)->post(route('timeline.delete', $post))->assertRedirect();

        $this->assertDatabaseMissing('timeline_posts', ['id' => $post->getKey()]);
    }

    public function test_classic_draws_the_control_for_an_administrator_and_says_whose_post_it_is(): void
    {
        $administrator = Member::factory()->administrator()->create();
        $post = TimelinePost::factory()->create();
        $reply = TimelinePost::factory()->replyTo($post)->create();

        foreach (['timeline.index', 'timeline.show'] as $route) {
            $this->actingAs($administrator)->get(route($route, $route === 'timeline.show' ? $post : []))
                ->assertSee(route('timeline.delete.show', $post), false)
                ->assertSee(route('timeline.delete.show', $reply), false)
                ->assertSee(self::NOTICE);
        }
        $this->actingAs($administrator)->get(route('timeline.delete.show', $post))->assertOk()->assertSee(self::NOTICE);

        $this->actingAs(Member::factory()->create())->get(route('timeline.show', $post))
            ->assertDontSee(route('timeline.delete.show', $post), false)
            ->assertDontSee(route('timeline.delete.show', $reply), false);
    }

    public function test_classic_says_nothing_of_the_role_on_the_administrators_own_post(): void
    {
        $administrator = Member::factory()->administrator()->create();
        $post = TimelinePost::factory()->create(['member_id' => $administrator->getKey()]);

        $this->actingAs($administrator)->get(route('timeline.show', $post))
            ->assertSee(route('timeline.delete.show', $post), false)
            ->assertDontSee(self::NOTICE);
        $this->actingAs($administrator)->get(route('timeline.delete.show', $post))->assertDontSee(self::NOTICE);
    }

    public function test_the_classic_home_activity_box_draws_the_control_for_an_administrator(): void
    {
        Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'allMemberActivityBox', 'sort_order' => 0]);
        app(GadgetService::class)->clearCache();
        $post = TimelinePost::factory()->create();

        $this->actingAs(Member::factory()->administrator()->create())->get('/')
            ->assertSee(route('timeline.delete.show', $post), false);
        $this->actingAs(Member::factory()->create())->get('/')
            ->assertSee($post->body)
            ->assertDontSee(route('timeline.delete.show', $post), false);
    }

    public function test_modern_marks_what_the_viewer_may_delete(): void
    {
        $this->modern();
        $author = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey()]);
        TimelinePost::factory()->replyTo($post)->create();

        $sees = fn (Member $viewer, bool $ofPost, bool $ofReply) => $this->actingAs($viewer)->get(route('timeline.show', $post))
            ->assertInertia(fn ($page) => $page->where('post.canDelete', $ofPost)->where('replies.data.0.canDelete', $ofReply));
        $sees(Member::factory()->administrator()->create(), true, true);
        $sees($author, true, false);
        $sees(Member::factory()->create(), false, false);
    }

    public function test_the_control_costs_a_feed_no_query_per_row(): void
    {
        $administrator = Member::factory()->administrator()->create();
        $queries = function () use ($administrator): int {
            $this->app['auth']->forgetGuards();
            $this->app->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($administrator->fresh())->get(route('timeline.index'))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        TimelinePost::factory()->count(2)->create();
        $queries();
        $few = $queries();
        TimelinePost::factory()->count(8)->create();

        $this->assertSame($few, $queries());
    }
}
