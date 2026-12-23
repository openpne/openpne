<?php

namespace Tests\Feature\GroupTopic\Modern;

use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GroupTopicRoutesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default']);
    }

    private function joined(Group $group, GroupRole $role = GroupRole::Member): Member
    {
        $member = Member::factory()->create();
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
            'role' => $role,
        ]);

        return $member;
    }

    public function test_modern_index_renders_the_board(): void
    {
        $group = Group::factory()->create();
        $member = $this->joined($group);
        GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        $this->actingAs($member)
            ->get(route('group.topics.index', $group))
            ->assertInertia(fn ($page) => $page
                ->component('group/topic/index')
                ->where('group.id', $group->getKey())
                ->has('topics.data', 1)
                ->has('topics.data.0.author')
                ->where('canPost', true)
            );
    }

    /** The row label reads the count: with the last comment gone the stamp must be the post's own, or "Posted" would name a comment's instant. */
    public function test_a_board_row_falls_back_to_the_posting_instant_once_its_last_comment_is_deleted(): void
    {
        $group = Group::factory()->create();
        $member = $this->joined($group);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'created_at' => '2026-03-01 09:00:00', 'bumped_at' => '2026-03-01 09:00:00']);
        $this->travelTo('2026-03-02 09:00:00');
        $this->actingAs($member)->post(route('group.topics.comment.store', $topic), ['body' => 'a comment'])->assertRedirect();
        $comment = GroupTopicComment::query()->sole();

        $lifted = $this->actingAs($member)->get(route('group.topics.index', $group))->viewData('page')['props']['topics']['data'][0];
        $this->actingAs($member)->post(route('group.topics.comment.delete', $comment))->assertRedirect();
        $settled = $this->actingAs($member)->get(route('group.topics.index', $group))->viewData('page')['props']['topics']['data'][0];
        $detail = $this->actingAs($member)->get(route('group.topics.show', $topic))->viewData('page')['props']['topic'];

        $this->assertSame(1, $lifted['commentCount']);
        $this->assertNotSame($detail['createdAt'], $lifted['bumpedAt']);
        $this->assertSame(0, $settled['commentCount']);
        $this->assertSame($detail['createdAt'], $settled['bumpedAt']);
        $this->assertNull($detail['editedAt']);
    }

    public function test_modern_show_renders_the_topic_with_its_comments(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        GroupTopicComment::factory()->create([
            'group_topic_id' => $topic->getKey(),
            'member_id' => $author->getKey(),
            'number' => 1,
        ]);

        $this->actingAs($author)
            ->get(route('group.topics.show', $topic))
            ->assertInertia(fn ($page) => $page
                ->component('group/topic/show')
                ->where('topic.id', $topic->getKey())
                ->where('thread.total', 1)
                ->has('thread.comments', 1)
                ->where('thread.comments.0.deletable', true)
                ->where('canComment', true)
                ->where('joinPending', false)
                ->where('canEdit', true)
                ->where('canDelete', true)
            );
    }

    public function test_modern_show_orders_comments_by_id_not_number(): void
    {
        // number is a racy label on migrated data; the thread pager orders by id, so Modern must
        // list comments in insertion order regardless of number (matching Classic).
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $first = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $author->getKey(), 'number' => 3]);
        $second = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $author->getKey(), 'number' => 1]);
        $third = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $author->getKey(), 'number' => 2]);

        $this->actingAs($author)
            ->get(route('group.topics.show', $topic))
            ->assertInertia(fn ($page) => $page
                ->where('thread.comments.0.id', $first->getKey())
                ->where('thread.comments.1.id', $second->getKey())
                ->where('thread.comments.2.id', $third->getKey())
            );
    }

    public function test_modern_show_paginates_the_comment_thread(): void
    {
        // Large threads must not serialize every comment: the pager caps a page at 20.
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        foreach (range(1, 25) as $n) {
            GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $author->getKey(), 'number' => $n]);
        }

        $this->actingAs($author)
            ->get(route('group.topics.show', $topic))
            ->assertInertia(fn ($page) => $page
                ->where('thread.total', 25)
                ->where('thread.lastPage', 2)
                ->where('thread.ascending', false)
                ->has('thread.comments', 20)
            );

        $this->actingAs($author)
            ->get(route('group.topics.show', ['topic' => $topic, 'page' => 2]))
            ->assertInertia(fn ($page) => $page->has('thread.comments', 5));
    }

    public function test_modern_show_returns_404_when_the_board_is_members_only_and_the_viewer_is_a_stranger(): void
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey()]);
        $stranger = Member::factory()->create();

        $this->actingAs($stranger)
            ->get(route('group.topics.show', $topic))
            ->assertNotFound();
    }

    public function test_a_reader_outside_the_group_is_told_of_the_request_they_have_waiting(): void
    {
        $group = Group::factory()->create(['register_policy' => JoinPolicy::Approval]);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey()]);

        $this->actingAs(Member::factory()->create())->post(route('group.join', $group));

        $this->get(route('group.topics.show', $topic))
            ->assertInertia(fn ($page) => $page->where('canComment', false)->where('joinPending', true));
    }

    public function test_modern_new_renders_the_form_for_a_member(): void
    {
        $group = Group::factory()->create();
        $member = $this->joined($group);

        $this->actingAs($member)
            ->get(route('group.topics.new', $group))
            ->assertInertia(fn ($page) => $page
                ->component('group/topic/edit')
                ->where('group.id', $group->getKey())
                ->where('topic', null)
                ->where('composeEditor', 'rich')
            );
    }

    public function test_modern_new_returns_404_for_a_non_member(): void
    {
        $group = Group::factory()->create();
        $stranger = Member::factory()->create();

        $this->actingAs($stranger)->get(route('group.topics.new', $group))->assertNotFound();
    }

    public function test_modern_store_creates_a_topic_and_redirects_to_show(): void
    {
        $group = Group::factory()->create();
        $member = $this->joined($group);

        $response = $this->actingAs($member)->post(route('group.topics.store', $group), [
            'name' => 'Modern Topic',
            'body' => 'Hello board',
        ]);

        $topic = GroupTopic::where('name', 'Modern Topic')->firstOrFail();
        $response->assertRedirect(route('group.topics.show', $topic));
        $this->assertDatabaseHas('group_topics', [
            'id' => $topic->getKey(),
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
        ]);
    }

    public function test_modern_edit_renders_the_form_for_the_author(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        $this->actingAs($author)
            ->get(route('group.topics.edit', $topic))
            ->assertInertia(fn ($page) => $page
                ->component('group/topic/edit')
                ->where('topic.id', $topic->getKey())
                ->where('group.id', $group->getKey())
                ->where('composeEditor', 'rich')
            );
    }

    public function test_modern_edit_returns_404_for_a_non_editor(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $stranger = Member::factory()->create();

        $this->actingAs($stranger)
            ->get(route('group.topics.edit', $topic))
            ->assertNotFound();
    }

    public function test_modern_update_edits_the_topic_and_redirects_to_show(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        $this->actingAs($author)
            ->post(route('group.topics.update', $topic), [
                'name' => 'Renamed',
                'body' => 'Rewritten',
            ])
            ->assertRedirect(route('group.topics.show', $topic));

        $this->assertDatabaseHas('group_topics', ['id' => $topic->getKey(), 'name' => 'Renamed', 'body' => 'Rewritten']);
    }

    public function test_modern_delete_removes_the_topic_and_redirects_to_the_community(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        $this->actingAs($author)
            ->post(route('group.topics.delete', $topic))
            ->assertRedirect(route('group.show', $group));

        $this->assertDatabaseMissing('group_topics', ['id' => $topic->getKey()]);
    }

    public function test_modern_delete_returns_404_for_a_non_editor(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $stranger = Member::factory()->create();

        $this->actingAs($stranger)
            ->post(route('group.topics.delete', $topic))
            ->assertNotFound();
        $this->assertDatabaseHas('group_topics', ['id' => $topic->getKey()]);
    }

    public function test_modern_only_serves_the_canonical_board_as_inertia(): void
    {
        // A modern_only install must not fall through to Classic Blade on the canonical route.
        config()->set('openpne.surface_mode', 'modern_only');
        $group = Group::factory()->create();
        $member = $this->joined($group);

        $this->actingAs($member)
            ->get(route('group.topics.index', $group))
            ->assertInertia(fn ($page) => $page->component('group/topic/index'));
    }

    public function test_a_sub_admin_is_offered_delete_but_not_edit_and_deletes_another_members_topic(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $subAdmin = $this->joined($group, GroupRole::SubAdmin);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $author->getKey()]);

        $this->actingAs($subAdmin)
            ->get(route('group.topics.show', $topic))
            ->assertInertia(fn ($page) => $page
                ->component('group/topic/show')
                ->where('canEdit', false)
                ->where('canDelete', true)
                ->where('thread.comments.0.deletable', true)
            );

        $this->actingAs($subAdmin)
            ->post(route('group.topics.delete', $topic))
            ->assertRedirect(route('group.show', $group));
        $this->assertDatabaseMissing('group_topics', ['id' => $topic->getKey()]);
    }
}
