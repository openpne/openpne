<?php

declare(strict_types=1);

namespace Tests\Feature\Group\Listeners;

use App\Features\Group\Actions\ApproveMember;
use App\Features\Group\Actions\DeclinePendingMember;
use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\Actions\JoinGroup;
use App\Features\Group\GroupRole;
use App\Mail\Template\MailTemplate;
use App\Models\Group;
use App\Models\Member;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\Group\GroupJoinedNotification;
use App\Notifications\Group\JoinRequestApprovedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class NotifyJoinRequestApprovedTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{Group, Member, Member, Member} group, the admin who approves, another admin, applicant */
    private function requested(): array
    {
        [$admin, $otherAdmin, $applicant] = Member::factory()->count(3)->create()->all();
        $group = Group::factory()->approval()->create();
        foreach ([$admin, $otherAdmin] as $member) {
            $group->members()->create(['member_id' => $member->getKey(), 'role' => GroupRole::Admin]);
        }
        app(JoinGroup::class)($applicant, $group);

        return [$group, $admin, $otherAdmin, $applicant];
    }

    public function test_the_applicant_is_told_and_the_approver_is_not(): void
    {
        [$group, $admin, $otherAdmin, $applicant] = $this->requested();
        Notification::fake();

        app(ApproveMember::class)($admin, $group, $applicant);

        Notification::assertSentTo(
            $applicant,
            JoinRequestApprovedNotification::class,
            fn (JoinRequestApprovedNotification $n, array $channels) => $channels === ['mail', 'database']
                && $n->group->is($group),
        );
        Notification::assertSentTo($otherAdmin, GroupJoinedNotification::class);
        Notification::assertNotSentTo($admin, GroupJoinedNotification::class);
    }

    public function test_the_row_opens_the_group(): void
    {
        [$group, $admin, , $applicant] = $this->requested();

        app(ApproveMember::class)($admin, $group, $applicant);

        $row = DatabaseNotification::query()->where('notifiable_id', $applicant->getKey())->sole();
        $this->assertSame(
            ['kind' => 'group_join_approved', 'group_id' => $group->getKey()],
            $row->data,
        );
        $this->actingAs($applicant)->post("/notifications/{$row->getKey()}/open")->assertRedirect("/groups/{$group->getKey()}");
    }

    public function test_a_group_deleted_before_delivery_leaves_no_failed_job(): void
    {
        config(['queue.default' => 'database']);
        // The request tells the admins, and the approval the applicant and the other admin.
        [$group, $admin, , $applicant] = $this->requested();
        app(ApproveMember::class)($admin, $group, $applicant);
        $this->assertGreaterThan(4, DB::table('jobs')->count());
        app(DeleteGroup::class)->purge($group);

        // The worker stops at 128 MB otherwise, which the tests before this one may have used up.
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_a_disabled_template_drops_the_mail_but_keeps_the_row(): void
    {
        DB::table('mail_templates')->insert(['key' => MailTemplate::GroupJoinApproved->value, 'is_enabled' => false]);
        [$group, $admin, , $applicant] = $this->requested();
        Notification::fake();

        app(ApproveMember::class)($admin, $group, $applicant);

        Notification::assertSentTo($applicant, JoinRequestApprovedNotification::class, fn ($n, array $channels) => $channels === ['database']);
    }

    public function test_someone_no_longer_in_the_group_is_not_told(): void
    {
        [$group, , , $applicant] = $this->requested();

        $this->assertFalse((new JoinRequestApprovedNotification($group))->shouldSend($applicant, 'database'));
    }

    public function test_someone_banned_while_the_request_waited_is_not_told(): void
    {
        [$group, $admin, , $applicant] = $this->requested();
        $applicant->forceFill(['is_login_rejected' => true])->save();

        app(ApproveMember::class)($admin, $group, $applicant);

        $this->assertSame(0, DatabaseNotification::query()->where('notifiable_id', $applicant->getKey())->count());
    }

    public function test_joining_an_open_group_or_being_declined_sends_no_approval(): void
    {
        [$group, $admin, , $applicant] = $this->requested();
        Notification::fake();

        app(DeclinePendingMember::class)($admin, $group, $applicant);
        app(JoinGroup::class)($applicant, Group::factory()->create());

        Notification::assertNotSentTo($applicant, JoinRequestApprovedNotification::class);
    }
}
