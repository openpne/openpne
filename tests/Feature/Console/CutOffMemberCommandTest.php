<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Features\AdminOperations\AdminOperationText;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\AiAccount\Actions\IssueMcpToken;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Models\AdminOperation;
use App\Models\AdminRoleInvite;
use App\Models\AiCallDestination;
use App\Models\Diary;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Support\OperatorTextFormat;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

final class CutOffMemberCommandTest extends TestCase
{
    use CapturesSecurityLog, RefreshDatabase;

    private Member $left;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.locale' => 'en', 'session.driver' => 'database']);
        $this->captureSecurityLog();
        // Whoever set the site up is most often member 1.
        $this->left = Member::factory()->administrator()->create(['id' => 1]);
    }

    public function test_the_first_member_loses_every_way_in_and_keeps_their_posts(): void
    {
        $successor = Member::factory()->administrator()->create();
        $ai = Member::factory()->aiAccount($this->left)->create();
        app(IssueMcpToken::class)($this->left);
        app(IssueMcpToken::class)($ai);
        AiCallDestination::create(['member_id' => $ai->id, 'kind' => DestinationKind::Webhook, 'url' => 'https://ai.example/hook', 'secret' => 'x']);
        $link = InviteLink::create(['member_id' => 1, 'token' => 'mine', 'max_uses' => null, 'without_email' => false, 'expires_at' => now()->addDay(), 'created_at' => now()]);
        $others = InviteLink::create(['member_id' => $successor->id, 'token' => 'theirs', 'max_uses' => null, 'without_email' => false, 'expires_at' => now()->addDay(), 'created_at' => now()]);
        RegistrationToken::create(['email' => 'friend@example.com', 'token' => 'a', 'source' => 'member_invite', 'inviter_id' => 1, 'created_at' => now()]);
        RegistrationToken::create(['email' => 'through@example.com', 'token' => 'b', 'source' => 'self', 'invite_link_id' => $link->id, 'created_at' => now()]);
        RegistrationToken::create(['email' => 'other@example.com', 'token' => 'c', 'source' => 'member_invite', 'inviter_id' => $successor->id, 'created_at' => now()]);
        DB::table('sessions')->insert(['id' => 'device', 'user_id' => 1, 'payload' => '', 'last_activity' => now()->getTimestamp()]);
        $diary = Diary::factory()->create(['member_id' => 1]);

        $this->artisan('openpne:member:cut-off', ['member' => '1', '--force' => true])
            ->expectsOutputToContain('apps and AIs ended: 2')
            ->assertSuccessful();

        $left = $this->left->fresh();
        $this->assertTrue($left->is_login_rejected);
        $this->assertFalse($left->isAdministrator());
        $this->assertTrue($successor->fresh()->isAdministrator());
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('ai_call_destinations', 0);
        $this->assertDatabaseMissing('sessions', ['user_id' => 1]);
        $this->assertSame([$others->id], InviteLink::pluck('id')->all());
        $this->assertSame(['other@example.com'], RegistrationToken::pluck('email')->all());
        $this->assertModelExists($diary);
        $this->assertOneSecurityEvent('member.cut_off');
        $this->assertDatabaseHas('admin_operations', ['operation' => AdminOperationType::InviteLinkStopped->value, 'member_id' => 1]);
    }

    #[TestWith([SnsSettingKey::HomeNotice, 'the home notice'])]
    #[TestWith([SnsSettingKey::LoginMessage, 'the login screen message'])]
    #[TestWith([SnsSettingKey::UserAgreement, 'the terms of service'])]
    #[TestWith([SnsSettingKey::PrivacyPolicy, 'the privacy policy'])]
    public function test_a_text_they_may_have_written_as_html_is_named_while_the_site_prints_it(SnsSettingKey $key, string $named): void
    {
        Member::factory()->administrator()->create();
        $this->setSnsSetting($key, '<img src="x" onerror="x()">');
        config(['openpne.security.operator_raw_html' => true]);
        $run = fn (): PendingCommand => $this->artisan('openpne:member:cut-off', ['member' => '1', '--force' => true]);

        $run()->doesntExpectOutputToContain('HTML written into')->assertSuccessful();

        $this->setSnsSetting($key->formatKey(), OperatorTextFormat::Html);
        $run()->expectsOutputToContain("HTML written into {$named}")->assertSuccessful();
    }

    public function test_the_last_administrator_is_refused_and_unchanged(): void
    {
        app(IssueMcpToken::class)($this->left);

        $this->artisan('openpne:member:cut-off', ['member' => '1', '--force' => true])->assertFailed();

        $this->assertTrue($this->left->fresh()->isAdministrator());
        $this->assertFalse($this->left->fresh()->is_login_rejected);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_it_shows_the_administrators_and_invites_it_cannot_judge(): void
    {
        Member::factory()->administrator()->create(['name' => 'Office', 'email' => 'office@example.com']);
        AdminRoleInvite::create(['email' => 'private@example.com', 'expires_at' => now()->addDay()->getTimestamp(), 'created_at' => now()]);
        RegistrationToken::create(['email' => 'from-the-panel@example.com', 'token' => 'a', 'source' => 'admin_invite', 'created_at' => now()]);

        $this->artisan('openpne:member:cut-off', ['member' => '1', '--force' => true])
            ->expectsOutputToContain('office@example.com')
            ->expectsOutputToContain('from-the-panel@example.com')
            ->expectsOutputToContain('openpne:admin:invite private@example.com --cancel')
            ->assertSuccessful();

        $this->assertDatabaseCount('admin_role_invites', 1);
    }

    public function test_an_ai_account_is_refused_by_the_name_of_its_owner(): void
    {
        $ai = Member::factory()->aiAccount($this->left)->create();

        $this->artisan('openpne:member:cut-off', ['member' => (string) $ai->id, '--force' => true])->assertFailed();

        $this->assertFalse($ai->fresh()->is_login_rejected);
    }

    public function test_an_administrator_invite_can_be_cancelled_with_its_link(): void
    {
        $this->artisan('openpne:admin:invite', ['email' => 'private@example.com'])->assertSuccessful();

        $this->artisan('openpne:admin:invite', ['email' => ' Private@example.com', '--cancel' => true])->assertSuccessful();

        $this->assertDatabaseCount('admin_role_invites', 0);
        $this->assertDatabaseCount('registration_tokens', 0);
        $this->assertSame('Cancelled the invite of a new administrator', AdminOperationText::headline(AdminOperation::where('operation', AdminOperationType::InvitationsRevoked->value)->sole()));
        $this->artisan('openpne:admin:invite', ['email' => 'private@example.com', '--cancel' => true])->assertFailed();
    }
}
