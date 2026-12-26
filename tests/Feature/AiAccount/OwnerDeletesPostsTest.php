<?php

declare(strict_types=1);

namespace Tests\Feature\AiAccount;

use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Visibility;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** docs/internals/mcp.md, "Running a bot member": nobody signs in as an AI account, so its owner takes back what it wrote. */
final class OwnerDeletesPostsTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    private Member $ai;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Member::factory()->create();
        $this->ai = Member::factory()->aiAccount($this->owner)->create();
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->ai->getKey(), 'role' => GroupRole::Member]);
    }

    /** @return array<string, array{Closure(self): Model, Closure(Model): string, Closure(self, Model): void}> the post, its delete address, and what closes it to the owner */
    public static function posts(): array
    {
        $membersOnly = static fn (self $test, Model $post) => $test->group->forceFill(['topic_read_access' => TopicReadAccess::MembersOnly])->save();
        $by = static fn (self $test): array => ['member_id' => $test->ai->getKey()];
        $in = static fn (self $test): array => ['group_id' => $test->group->getKey()];

        return [
            'diary' => [static fn (self $t) => Diary::factory()->create([...$by($t), 'visibility' => Visibility::Members]), static fn (Model $p) => "/diary/delete/{$p->getKey()}",
                static fn (self $t, Model $p) => $p->forceFill(['visibility' => Visibility::Friends])->save()],
            'diary comment' => [static fn (self $t) => DiaryComment::factory()->create([...$by($t), 'diary_id' => Diary::factory()->create(['visibility' => Visibility::Members])->getKey()]), static fn (Model $p) => "/diary/comment/delete/{$p->getKey()}",
                static fn (self $t, Model $p) => $p->diary->forceFill(['visibility' => Visibility::Friends])->save()],
            'timeline post' => [static fn (self $t) => TimelinePost::factory()->create([...$by($t), 'visibility' => Visibility::Members]), static fn (Model $p) => "/timeline/delete/{$p->getKey()}",
                static fn (self $t, Model $p) => $p->forceFill(['visibility' => Visibility::Friends])->save()],
            'topic' => [static fn (self $t) => GroupTopic::factory()->create([...$by($t), ...$in($t)]), static fn (Model $p) => "/topics/{$p->getKey()}/delete", $membersOnly],
            'topic comment' => [static fn (self $t) => GroupTopicComment::factory()->create([...$by($t), 'group_topic_id' => GroupTopic::factory()->create($in($t))->getKey()]), static fn (Model $p) => "/topics/comments/{$p->getKey()}/delete", $membersOnly],
            'event' => [static fn (self $t) => GroupEvent::factory()->create([...$by($t), ...$in($t)]), static fn (Model $p) => "/events/{$p->getKey()}/delete", $membersOnly],
            'event comment' => [static fn (self $t) => GroupEventComment::factory()->create([...$by($t), 'group_event_id' => GroupEvent::factory()->create($in($t))->getKey()]), static fn (Model $p) => "/events/comments/{$p->getKey()}/delete", $membersOnly],
            'talk message' => [static fn (self $t) => GroupMessage::factory()->create([...$by($t), ...$in($t)]), static fn (Model $p) => "/groups/{$p->group_id}/talk/messages/{$p->getKey()}/delete", $membersOnly],
        ];
    }

    #[DataProvider('posts')]
    public function test_the_owner_deletes_what_the_account_wrote_where_they_can_see_it(Closure $make, Closure $address, Closure $close): void
    {
        $post = $make($this);

        // Neither another member nor the owner of another account.
        $this->actingAs(Member::factory()->aiAccount()->create()->owner)->post($address($post))->assertNotFound();
        $this->assertModelExists($post);

        $close($this, $post);
        $this->actingAs($this->owner)->post($address($post))->assertNotFound();
        $this->assertModelExists($post);

        $open = $make($this);
        $this->group->forceFill(['topic_read_access' => TopicReadAccess::Everyone])->save();
        $this->actingAs($this->owner)->post($address($open))->assertRedirect();
        $this->assertModelMissing($open);
    }

    /** It is the owner's doing, not an administrator's, whatever role they hold. */
    public function test_deleting_as_the_owner_is_no_operation_of_an_administrator(): void
    {
        $this->owner->forceFill(['admin_granted_at' => now()])->save();
        $post = TimelinePost::factory()->create(['member_id' => $this->ai->getKey(), 'visibility' => Visibility::Members]);
        $this->actingAs($this->owner);

        config(['openpne.surface_mode' => 'modern_only']);
        $this->get("/timeline/{$post->getKey()}")->assertInertia(fn (AssertableInertia $page) => $page->where('post.canDelete', true)->where('post.deletesAsAdministrator', false));
        config(['openpne.surface_mode' => 'classic_only']);
        foreach (["/timeline/{$post->getKey()}", "/timeline/deleteConfirm/{$post->getKey()}"] as $page) {
            $this->get($page)->assertSee("/timeline/delete/{$post->getKey()}")->assertDontSee('As an administrator');
        }

        $this->post("/timeline/delete/{$post->getKey()}")->assertRedirect();

        $this->assertModelMissing($post);
        $this->assertSame(0, DB::table('admin_operations')->count());
    }

    /** They take back the account's words, and do not moderate in its place. */
    public function test_what_others_wrote_under_a_post_of_the_account_stays(): void
    {
        $by = ['member_id' => $this->ai->getKey()];
        $in = ['group_id' => $this->group->getKey()];
        $comments = [
            '/diary/comment/delete/%d' => DiaryComment::factory()->create(['diary_id' => Diary::factory()->create([...$by, 'visibility' => Visibility::Members])->getKey()]),
            '/topics/comments/%d/delete' => GroupTopicComment::factory()->create(['group_topic_id' => GroupTopic::factory()->create([...$by, ...$in])->getKey()]),
            '/events/comments/%d/delete' => GroupEventComment::factory()->create(['group_event_id' => GroupEvent::factory()->create([...$by, ...$in])->getKey()]),
        ];

        foreach ($comments as $address => $comment) {
            $this->actingAs($this->owner)->post(sprintf($address, $comment->getKey()))->assertNotFound();
            $this->assertModelExists($comment);
        }
    }

    public function test_the_comments_of_the_account_cost_no_query_each(): void
    {
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $count = function (int $comments) use ($diary): int {
            DiaryComment::factory()->count($comments)->create(['diary_id' => $diary->getKey(), 'member_id' => $this->ai->getKey()]);
            // The first view looks for the link of each new comment.
            $this->actingAs($this->owner)->get("/diary/{$diary->getKey()}")->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->owner)->get("/diary/{$diary->getKey()}")->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $count(1);
        $few = $count(1);
        $this->assertSame($few, $count(8));
    }

    public function test_a_diary_offers_it_on_either_look_and_leads_back_to_the_list_of_the_account(): void
    {
        $diary = Diary::factory()->create(['member_id' => $this->ai->getKey(), 'visibility' => Visibility::Members]);
        $this->actingAs($this->owner);

        config(['openpne.surface_mode' => 'modern_only']);
        $this->get("/diary/{$diary->getKey()}")->assertInertia(fn (AssertableInertia $page) => $page->where('diary.canDelete', true));

        config(['openpne.surface_mode' => 'classic_only']);
        $this->get("/diary/{$diary->getKey()}")->assertSee("/diary/deleteConfirm/{$diary->getKey()}")->assertDontSee("/diary/edit/{$diary->getKey()}");
        $this->get("/diary/deleteConfirm/{$diary->getKey()}")->assertOk();
        $this->get("/diary/edit/{$diary->getKey()}")->assertNotFound();
        $this->post("/diary/delete/{$diary->getKey()}")->assertRedirect("/diary/listMember/{$this->ai->getKey()}");
    }
}
