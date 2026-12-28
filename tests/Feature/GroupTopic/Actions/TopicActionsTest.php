<?php

namespace Tests\Feature\GroupTopic\Actions;

use App\Features\Group\GroupRole;
use App\Features\GroupTopic\Actions\CreateTopic;
use App\Features\GroupTopic\Actions\CreateTopicComment;
use App\Features\GroupTopic\Actions\DeleteTopic;
use App\Features\GroupTopic\Actions\DeleteTopicComment;
use App\Features\GroupTopic\Actions\UpdateTopic;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\GroupTopic\Exceptions\GroupTopicActionFailure;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Files\ImageEdit;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Support\BodyFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TopicActionsTest extends TestCase
{
    use RefreshDatabase;

    private function joined(Group $group, GroupRole $role): Member
    {
        $member = Member::factory()->create();
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
            'role' => $role,
        ]);

        return $member;
    }

    private function assertFails(callable $run, GroupTopicActionFailure $reason): void
    {
        try {
            $run();
            $this->fail("expected GroupTopicActionException [{$reason->value}]");
        } catch (GroupTopicActionException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function test_create_topic_sets_the_author_and_activity_timestamp(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);

        $topic = app(CreateTopic::class)($author, $group, new GroupTopicFormData('Welcome', 'Say hi here.'));

        $this->assertSame($group->getKey(), $topic->group_id);
        $this->assertSame($author->getKey(), $topic->member_id);
        $this->assertTrue($topic->bumped_at->equalTo($topic->created_at));
        $this->assertNull($topic->edited_at);
    }

    public function test_create_topic_is_blocked_when_posting_is_admin_only(): void
    {
        $group = Group::factory()->create(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        $member = $this->joined($group, GroupRole::Member);

        $this->assertFails(
            fn () => app(CreateTopic::class)($member, $group, new GroupTopicFormData('No', 'Nope.')),
            GroupTopicActionFailure::CannotPost,
        );
    }

    /** Each page loads the topic before it waits for the other's save. */
    public function test_a_save_that_waited_for_another_stands_whole(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey(), 'body' => 'As it was']);
        $waiting = $topic->fresh();

        app(UpdateTopic::class)($author, $topic, new GroupTopicFormData('First', 'Changed'), ImageEdit::none());
        app(UpdateTopic::class)($author, $waiting, new GroupTopicFormData('Second', 'As it was'), ImageEdit::none());

        $this->assertSame(['Second', 'As it was'], [$topic->fresh()->name, $topic->fresh()->body]);
    }

    public function test_update_topic_sets_edited_at_only_on_a_content_change_and_never_lifts_the_board(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        DB::table('group_topics')->where('id', $topic->getKey())->update([
            'updated_at' => now()->subDay(),
            'bumped_at' => now()->subDay(),
        ]);

        // No-op edit (same content) does not touch the timestamps.
        app(UpdateTopic::class)($author, $topic->fresh(), new GroupTopicFormData($topic->name, $topic->body), ImageEdit::none());
        $this->assertTrue($topic->fresh()->updated_at->lessThan(now()->subHour()));
        $this->assertNull($topic->fresh()->edited_at);

        // A real edit sets edited_at (and Laravel's updated_at) but leaves the board key alone.
        app(UpdateTopic::class)($author, $topic->fresh(), new GroupTopicFormData('Edited', $topic->body), ImageEdit::none());
        $fresh = $topic->fresh();
        $this->assertSame('Edited', $fresh->name);
        $this->assertTrue($fresh->updated_at->greaterThan(now()->subMinute()));
        $this->assertTrue($fresh->edited_at->greaterThan(now()->subMinute()));
        $this->assertTrue($fresh->bumped_at->lessThan(now()->subHour()));
    }

    public function test_update_topic_cannot_change_an_op3_rows_format(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $author->getKey(),
            'format' => BodyFormat::Op3,
        ]);

        app(UpdateTopic::class)($author, $topic, new GroupTopicFormData('Edited', 'b', BodyFormat::Markdown), ImageEdit::none());

        $this->assertSame(BodyFormat::Op3, $topic->fresh()->format);
    }

    public function test_update_topic_is_blocked_for_a_non_author_non_admin(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $other = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        $this->assertFails(
            fn () => app(UpdateTopic::class)($other, $topic, new GroupTopicFormData('Hijack', 'No.'), ImageEdit::none()),
            GroupTopicActionFailure::CannotEdit,
        );
    }

    public function test_delete_topic_removes_it_and_cascades_comments(): void
    {
        $group = Group::factory()->create();
        $admin = $this->joined($group, GroupRole::Admin);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $admin->getKey()]);
        GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey()]);

        (new DeleteTopic)($admin, $topic);

        $this->assertDatabaseMissing('group_topics', ['id' => $topic->getKey()]);
        $this->assertSame(0, GroupTopicComment::query()->count());
    }

    public function test_comments_are_numbered_per_topic_and_lift_the_board_timestamp(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        DB::table('group_topics')->where('id', $topic->getKey())->update(['updated_at' => now()->subDay(), 'bumped_at' => now()->subDay()]);

        $first = app(CreateTopicComment::class)($author, $topic, 'one');
        $second = app(CreateTopicComment::class)($author, $topic, 'two');
        $third = app(CreateTopicComment::class)($author, $topic, 'three');

        $this->assertSame([1, 2, 3], [$first->number, $second->number, $third->number]);
        // A new comment lifts the topic on the board without a model save.
        $this->assertTrue($topic->fresh()->bumped_at->greaterThan(now()->subMinute()));
        $this->assertTrue($topic->fresh()->updated_at->lessThan(now()->subHour()));
    }

    public function test_deleting_a_comment_settles_the_topic_back_to_its_last_surviving_comment(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Admin);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey(), 'created_at' => '2026-03-01 09:00:00']);
        $early = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'number' => 1, 'created_at' => '2026-03-01 10:00:00']);
        $late = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'number' => 2, 'created_at' => '2026-03-01 11:00:00']);
        DB::table('group_topics')->where('id', $topic->getKey())->update(['bumped_at' => '2026-03-01 11:00:00']);

        app(DeleteTopicComment::class)($author, $late);
        $this->assertTrue($topic->fresh()->bumped_at->equalTo('2026-03-01 10:00:00'));

        app(DeleteTopicComment::class)($author, $early);
        $this->assertTrue($topic->fresh()->bumped_at->equalTo('2026-03-01 09:00:00'));
    }

    public function test_commenting_is_blocked_for_a_non_member(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $stranger = Member::factory()->create();

        $this->assertFails(
            fn () => app(CreateTopicComment::class)($stranger, $topic, 'intruding'),
            GroupTopicActionFailure::CannotComment,
        );
    }

    public function test_delete_comment_is_blocked_for_an_unrelated_member(): void
    {
        $group = Group::factory()->create();
        $commenter = $this->joined($group, GroupRole::Member);
        $other = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey()]);
        $comment = GroupTopicComment::factory()->create([
            'group_topic_id' => $topic->getKey(),
            'member_id' => $commenter->getKey(),
        ]);

        $this->assertFails(
            fn () => (new DeleteTopicComment)($other, $comment),
            GroupTopicActionFailure::CannotDeleteComment,
        );

        (new DeleteTopicComment)($commenter, $comment);
        $this->assertDatabaseMissing('group_topic_comments', ['id' => $comment->getKey()]);
    }

    public function test_a_sub_admin_deletes_another_members_topic_and_comment_where_a_plain_member_cannot(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $subAdmin = $this->joined($group, GroupRole::SubAdmin);
        $other = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $comment = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $author->getKey()]);

        $this->assertFails(fn () => (new DeleteTopic)($other, $topic), GroupTopicActionFailure::CannotDelete);
        $this->assertFails(fn () => (new DeleteTopicComment)($other, $comment), GroupTopicActionFailure::CannotDeleteComment);
        $this->assertDatabaseHas('group_topic_comments', ['id' => $comment->getKey()]);
        $this->assertDatabaseHas('group_topics', ['id' => $topic->getKey()]);

        $this->assertFails(
            fn () => app(UpdateTopic::class)($subAdmin, $topic, new GroupTopicFormData('Hijack', 'No.'), ImageEdit::none()),
            GroupTopicActionFailure::CannotEdit,
        );

        (new DeleteTopicComment)($subAdmin, $comment);
        $this->assertDatabaseMissing('group_topic_comments', ['id' => $comment->getKey()]);

        (new DeleteTopic)($subAdmin, $topic);
        $this->assertDatabaseMissing('group_topics', ['id' => $topic->getKey()]);
    }
}
