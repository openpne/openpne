<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\Actions\DemoteSubAdmin;
use App\Features\Group\GroupRole;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Member;

/** Who may do what, asked of the rules themselves. That the routes apply them is in EventRefusalsTest. */
class EventAccessTest extends GroupEventTestCase
{
    public function test_a_board_is_read_by_everyone_or_by_the_groups_members(): void
    {
        [$member, $stranger] = [$this->joined(), Member::factory()->create()];

        $this->group->topic_read_access = TopicReadAccess::Everyone;
        $this->assertTrue(GroupEventAccess::canViewBoard($this->group, $member));
        $this->assertTrue(GroupEventAccess::canViewBoard($this->group, $stranger));

        $this->group->topic_read_access = TopicReadAccess::MembersOnly;
        $this->assertTrue(GroupEventAccess::canViewBoard($this->group, $member));
        $this->assertFalse(GroupEventAccess::canViewBoard($this->group, $stranger));
    }

    public function test_events_are_posted_by_members_or_by_admins_alone_who_do_not_keep_members_from_taking_part(): void
    {
        [$admin, $member, $stranger] = [$this->joined(GroupRole::Admin), $this->joined(), Member::factory()->create()];

        $this->group->update(['topic_post_authority' => TopicPostAuthority::Members]);
        $this->assertTrue(GroupEventAccess::canPostEvent($this->group, $member));
        $this->assertFalse(GroupEventAccess::canPostEvent($this->group, $stranger));

        $this->group->update(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        $this->assertTrue(GroupEventAccess::canPostEvent($this->group, $admin));
        $this->assertFalse(GroupEventAccess::canPostEvent($this->group, $member));

        $event = $this->event(['member_id' => $admin->getKey()]);
        $this->assertTrue(GroupEventAccess::canComment($event, $member));
        $this->assertTrue(GroupEventAccess::canParticipate($event, $member));
        $this->assertFalse(GroupEventAccess::canComment($event, $stranger));
        $this->assertFalse(GroupEventAccess::canParticipate($event, $stranger));
    }

    public function test_who_edits_and_deletes_an_event_and_its_comments(): void
    {
        [$author, $commenter, $other] = [$this->joined(), $this->joined(), $this->joined()];
        [$admin, $subAdmin, $stranger] = [$this->joined(GroupRole::Admin), $this->joined(GroupRole::SubAdmin), Member::factory()->create()];
        $event = $this->event(['member_id' => $author->getKey()]);
        $comment = $this->comment($event, $commenter);
        $ofNobody = $this->comment($event, null);

        $may = fn (Member $member): array => [
            'edit' => GroupEventAccess::canEditEvent($event, $member),
            'delete' => GroupEventAccess::canDeleteEvent($event, $member),
            'delete the comment' => GroupEventAccess::canDeleteComment($comment, $member),
            'delete the comment of a withdrawn member' => GroupEventAccess::canDeleteComment($ofNobody, $member),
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
            $this->assertFalse(GroupEventAccess::canDeleteEvent($event->fresh(), $former));
            $this->assertFalse(GroupEventAccess::canDeleteComment($comment->fresh(), $former));
        }

        $this->leave($author);
        $this->assertFalse(GroupEventAccess::canEditEvent($event->fresh(), $author));
        $this->assertFalse(GroupEventAccess::canDeleteEvent($event->fresh(), $author));
    }
}
