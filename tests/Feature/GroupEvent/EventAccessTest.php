<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\Actions\DemoteSubAdmin;
use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Post\PostAccess;
use App\Models\Member;

/** Who may do what, asked of the rules themselves. That the routes apply them is in EventRefusalsTest. */
class EventAccessTest extends GroupEventTestCase
{
    public function test_a_board_is_read_by_everyone_or_by_the_groups_members(): void
    {
        [$member, $stranger] = [$this->joined(), Member::factory()->create()];

        $this->group->topic_read_access = TopicReadAccess::Everyone;
        $this->assertTrue(PostAccess::canViewBoard($this->group, $member));
        $this->assertTrue(PostAccess::canViewBoard($this->group, $stranger));

        $this->group->topic_read_access = TopicReadAccess::MembersOnly;
        $this->assertTrue(PostAccess::canViewBoard($this->group, $member));
        $this->assertFalse(PostAccess::canViewBoard($this->group, $stranger));
    }

    public function test_events_are_posted_by_members_or_by_admins_alone_who_do_not_keep_members_from_taking_part(): void
    {
        [$admin, $member, $stranger] = [$this->joined(GroupRole::Admin), $this->joined(), Member::factory()->create()];

        $this->group->update(['topic_post_authority' => TopicPostAuthority::Members]);
        $this->assertTrue(PostAccess::canPost($this->group, $member));
        $this->assertFalse(PostAccess::canPost($this->group, $stranger));

        $this->group->update(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        $this->assertTrue(PostAccess::canPost($this->group, $admin));
        $this->assertFalse(PostAccess::canPost($this->group, $member));

        $event = $this->event(['member_id' => $admin->getKey()]);
        $this->assertTrue(PostAccess::canAnswer($member, $event));
        $this->assertTrue(PostAccess::canAnswer($member, $event));
        $this->assertFalse(PostAccess::canAnswer($stranger, $event));
        $this->assertFalse(PostAccess::canAnswer($stranger, $event));
    }

    public function test_who_edits_and_deletes_an_event_and_its_comments(): void
    {
        [$author, $commenter, $other] = [$this->joined(), $this->joined(), $this->joined()];
        [$admin, $subAdmin, $stranger] = [$this->joined(GroupRole::Admin), $this->joined(GroupRole::SubAdmin), Member::factory()->create()];
        $event = $this->event(['member_id' => $author->getKey()]);
        $comment = $this->comment($event, $commenter);
        $ofNobody = $this->comment($event, null);

        $may = fn (Member $member): array => [
            'edit' => PostAccess::canEdit($member, $event),
            'delete' => PostAccess::canDelete($member, $event),
            'delete the comment' => PostAccess::canDelete($member, $comment),
            'delete the comment of a withdrawn member' => PostAccess::canDelete($member, $ofNobody),
        ];

        $this->assertSame([true, true, true, true], array_values($may($author)), 'the author');
        $this->assertSame([true, true, true, true], array_values($may($admin)), 'the admin');
        $this->assertSame([false, true, true, true], array_values($may($subAdmin)), 'a sub-admin');
        $this->assertSame([false, false, true, false], array_values($may($commenter)), 'the commenter');
        $this->assertSame([false, false, false, false], array_values($may($other)), 'another member');
        $this->assertSame([false, false, false, false], array_values($may($stranger)), 'someone outside the group');
    }

    public function test_leaving_the_group_or_the_role_takes_the_rights_away(): void
    {
        [$author, $demoted, $departed] = [$this->joined(), $this->joined(GroupRole::SubAdmin), $this->joined(GroupRole::SubAdmin)];
        $event = $this->event(['member_id' => $author->getKey()]);
        $comment = $this->comment($event, $author);

        app(DemoteSubAdmin::class)($this->joined(GroupRole::Admin), $this->group, $demoted);
        $this->leave($departed);
        foreach ([$demoted, $departed] as $former) {
            $this->assertFalse(PostAccess::canDelete($former, $event->fresh()));
            $this->assertFalse(PostAccess::canDelete($former, $comment->fresh()));
        }

        $this->leave($author);
        $this->assertFalse(PostAccess::canEdit($author, $event->fresh()));
        $this->assertFalse(PostAccess::canDelete($author, $event->fresh()));
    }
}
