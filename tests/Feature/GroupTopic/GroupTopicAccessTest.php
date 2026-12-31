<?php

namespace Tests\Feature\GroupTopic;

use App\Features\Group\Actions\DemoteSubAdmin;
use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Post\PostAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GroupTopicAccessTest extends TestCase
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

    public function test_read_access_everyone_admits_any_signed_in_member(): void
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        $member = $this->joined($group, GroupRole::Member);
        $stranger = Member::factory()->create();

        $this->assertTrue(PostAccess::canViewBoard($group, $member));
        $this->assertTrue(PostAccess::canViewBoard($group, $stranger));
    }

    public function test_read_access_members_only_excludes_non_members(): void
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $member = $this->joined($group, GroupRole::Member);
        $stranger = Member::factory()->create();

        $this->assertTrue(PostAccess::canViewBoard($group, $member));
        $this->assertFalse(PostAccess::canViewBoard($group, $stranger));
    }

    public function test_post_authority_members_lets_any_member_post(): void
    {
        $group = Group::factory()->create(['topic_post_authority' => TopicPostAuthority::Members]);
        $member = $this->joined($group, GroupRole::Member);
        $stranger = Member::factory()->create();

        $this->assertTrue(PostAccess::canPost($group, $member));
        $this->assertFalse(PostAccess::canPost($group, $stranger));
    }

    public function test_post_authority_admins_only_limits_posting_to_admins(): void
    {
        $group = Group::factory()->create(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        $admin = $this->joined($group, GroupRole::Admin);
        $member = $this->joined($group, GroupRole::Member);

        $this->assertTrue(PostAccess::canPost($group, $admin));
        $this->assertFalse(PostAccess::canPost($group, $member));
    }

    public function test_admins_only_board_still_lets_members_comment(): void
    {
        $group = Group::factory()->create(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        $admin = $this->joined($group, GroupRole::Admin);
        $member = $this->joined($group, GroupRole::Member);
        $stranger = Member::factory()->create();
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $admin->getKey()]);

        $this->assertTrue(PostAccess::canAnswer($member, $topic));
        $this->assertFalse(PostAccess::canAnswer($stranger, $topic));
    }

    public function test_topic_is_editable_by_its_author_a_member_and_by_admins(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $admin = $this->joined($group, GroupRole::Admin);
        $otherMember = $this->joined($group, GroupRole::Member);
        $stranger = Member::factory()->create();
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        $this->assertTrue(PostAccess::canEdit($author, $topic));
        $this->assertTrue(PostAccess::canEdit($admin, $topic));
        $this->assertFalse(PostAccess::canEdit($otherMember, $topic));
        $this->assertFalse(PostAccess::canEdit($stranger, $topic));
    }

    public function test_an_author_who_left_the_community_can_no_longer_edit(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        GroupMember::query()
            ->where('group_id', $group->getKey())
            ->where('member_id', $author->getKey())
            ->delete();

        $this->assertFalse(PostAccess::canEdit($author, $topic->fresh()));
    }

    public function test_comment_is_deletable_by_its_author_the_topic_author_and_admins(): void
    {
        $group = Group::factory()->create();
        $topicAuthor = $this->joined($group, GroupRole::Member);
        $admin = $this->joined($group, GroupRole::Admin);
        $commenter = $this->joined($group, GroupRole::Member);
        $otherMember = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $topicAuthor->getKey()]);
        $comment = GroupTopicComment::factory()->create([
            'group_topic_id' => $topic->getKey(),
            'member_id' => $commenter->getKey(),
        ]);

        $this->assertTrue(PostAccess::canDelete($commenter, $comment));
        $this->assertTrue(PostAccess::canDelete($topicAuthor, $comment));
        $this->assertTrue(PostAccess::canDelete($admin, $comment));
        $this->assertFalse(PostAccess::canDelete($otherMember, $comment));
    }

    public function test_a_withdrawn_commenter_cannot_be_impersonated_for_deletion(): void
    {
        $group = Group::factory()->create();
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey()]);
        // member_id null = the commenter withdrew; an ordinary member is not its author.
        $comment = GroupTopicComment::factory()->create([
            'group_topic_id' => $topic->getKey(),
            'member_id' => null,
        ]);
        $member = $this->joined($group, GroupRole::Member);

        $this->assertFalse(PostAccess::canDelete($member, $comment->fresh()));
    }

    public function test_a_sub_admin_may_delete_another_members_topic_but_not_edit_it(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $subAdmin = $this->joined($group, GroupRole::SubAdmin);
        $otherMember = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        $this->assertTrue(PostAccess::canDelete($subAdmin, $topic));
        $this->assertFalse(PostAccess::canEdit($subAdmin, $topic));
        $this->assertTrue(PostAccess::canDelete($author, $topic));
        $this->assertFalse(PostAccess::canDelete($otherMember, $topic));
        $this->assertFalse(PostAccess::canDelete(Member::factory()->create(), $topic));
    }

    public function test_a_sub_admin_may_delete_another_members_comment(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $subAdmin = $this->joined($group, GroupRole::SubAdmin);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $comment = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $author->getKey()]);

        $this->assertTrue(PostAccess::canDelete($subAdmin, $comment));
    }

    public function test_a_demoted_or_departed_sub_admin_can_no_longer_delete(): void
    {
        $group = Group::factory()->create();
        $admin = $this->joined($group, GroupRole::Admin);
        $author = $this->joined($group, GroupRole::Member);
        $demoted = $this->joined($group, GroupRole::SubAdmin);
        $departed = $this->joined($group, GroupRole::SubAdmin);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $comment = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $author->getKey()]);

        app(DemoteSubAdmin::class)($admin, $group, $demoted);
        GroupMember::query()->where('group_id', $group->getKey())->where('member_id', $departed->getKey())->delete();

        foreach ([$demoted, $departed] as $former) {
            $this->assertFalse(PostAccess::canDelete($former, $topic->fresh()));
            $this->assertFalse(PostAccess::canDelete($former, $comment->fresh()));
        }
    }

    public function test_an_author_who_left_the_group_can_no_longer_delete_their_topic(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        GroupMember::query()->where('group_id', $group->getKey())->where('member_id', $author->getKey())->delete();

        $this->assertFalse(PostAccess::canDelete($author, $topic->fresh()));
    }
}
