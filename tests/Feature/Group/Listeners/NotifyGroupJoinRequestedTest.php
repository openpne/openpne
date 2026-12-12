<?php

declare(strict_types=1);

namespace Tests\Feature\Group\Listeners;

use App\Features\Group\Actions\JoinGroup;
use App\Features\Group\Events\GroupJoinRequested;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Listeners\Group\NotifyGroupJoinRequested;
use App\Mail\Template\MailTemplate;
use App\Models\Group;
use App\Models\Member;
use App\Notifications\Group\GroupJoinRequestedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class NotifyGroupJoinRequestedTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifies_every_admin_and_no_one_else(): void
    {
        Notification::fake();
        [$admin1, $admin2, $sub, $plain, $requester] = Member::factory()->count(5)->create()->all();
        $group = Group::factory()->create();
        $this->addMember($group, $admin1, GroupRole::Admin);
        $this->addMember($group, $admin2, GroupRole::Admin);
        $this->addMember($group, $sub, GroupRole::SubAdmin);
        $this->addMember($group, $plain, GroupRole::Member);

        $this->handle($group, $requester);

        foreach ([$admin1, $admin2] as $admin) {
            Notification::assertSentTo(
                $admin,
                GroupJoinRequestedNotification::class,
                fn (GroupJoinRequestedNotification $n, array $channels) => $n->requester->is($requester)
                    && $channels === ['mail', 'database'],
            );
        }
        // A sub-admin cannot approve, so the request is not theirs to answer.
        Notification::assertNotSentTo([$sub, $plain, $requester], GroupJoinRequestedNotification::class);
    }

    /** Fixture: the per-group switch is worded for joins, and OpenPNE 3 never applied it to a request. */
    public function test_the_join_notice_opt_out_does_not_silence_requests(): void
    {
        Notification::fake();
        [$admin, $requester] = Member::factory()->count(2)->create()->all();
        $group = Group::factory()->create(['is_join_notification_enabled' => false]);
        $this->addMember($group, $admin, GroupRole::Admin);

        $this->handle($group, $requester);

        Notification::assertSentTo($admin, GroupJoinRequestedNotification::class);
    }

    public function test_skips_a_banned_admin_and_one_blocked_against_the_requester(): void
    {
        Notification::fake();
        [$banned, $blocking, $requester] = Member::factory()->count(3)->create()->all();
        $banned->forceFill(['is_login_rejected' => true])->save();
        DB::table('member_blocks')->insert(['blocker_id' => $blocking->getKey(), 'blocked_id' => $requester->getKey(), 'created_at' => now()]);
        $group = Group::factory()->create();
        $this->addMember($group, $banned, GroupRole::Admin);
        $this->addMember($group, $blocking, GroupRole::Admin);

        $this->handle($group, $requester);

        Notification::assertNothingSent();
    }

    public function test_a_disabled_template_drops_mail_but_keeps_the_database_record(): void
    {
        Notification::fake();
        [$admin, $requester] = Member::factory()->count(2)->create()->all();
        $group = Group::factory()->create();
        $this->addMember($group, $admin, GroupRole::Admin);
        DB::table('mail_templates')->insert(['key' => MailTemplate::GroupJoinRequestNotice->value, 'is_enabled' => false]);

        $this->handle($group, $requester);

        Notification::assertSentTo(
            $admin,
            GroupJoinRequestedNotification::class,
            fn (GroupJoinRequestedNotification $n, array $channels) => $channels === ['database'],
        );
    }

    public function test_applying_to_an_approval_group_notifies_through_auto_discovery(): void
    {
        Notification::fake();
        [$admin, $requester] = Member::factory()->count(2)->create()->all();
        $group = Group::factory()->create(['register_policy' => JoinPolicy::Approval]);
        $this->addMember($group, $admin, GroupRole::Admin);

        app(JoinGroup::class)($requester, $group);

        Notification::assertSentTo($admin, GroupJoinRequestedNotification::class);
    }

    public function test_the_mail_names_the_requester_and_the_group_and_links_the_pending_page(): void
    {
        [$admin, $requester] = Member::factory()->count(2)->create()->all();
        $requester->forceFill(['name' => 'Bob'])->save();
        $group = Group::factory()->create(['name' => 'Hiking']);
        $pending = route('group.members.pending', ['group' => $group->getKey()]);
        $notification = new GroupJoinRequestedNotification($group, $requester);

        $ja = $this->renderMailText($notification->toMail($admin));
        $this->assertStringContainsString('Bob さんから Hiking', $ja);
        $this->assertStringContainsString($pending, $ja);

        app()->setLocale('en');
        $en = $this->renderMailText($notification->toMail($admin));
        $this->assertStringContainsString('Bob asked to join your group, Hiking.', $en);
        $this->assertStringContainsString($pending, $en);
    }

    /** The notice re-checks the request before it sends, so the fixture holds a real one. */
    private function handle(Group $group, Member $requester): void
    {
        DB::table('group_join_requests')->insertOrIgnore(['group_id' => $group->getKey(), 'member_id' => $requester->getKey(), 'created_at' => now()]);
        app(NotifyGroupJoinRequested::class)->handle(new GroupJoinRequested($group, $requester));
    }

    private function addMember(Group $group, Member $member, GroupRole $role): void
    {
        $group->members()->create(['member_id' => $member->getKey(), 'role' => $role]);
    }
}
