<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\GroupTopic\Actions\CreateTopicComment;
use App\Features\GroupTopic\Actions\UpdateTopic;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Filament\Widgets\MfaReminderWidget;
use App\Filament\Widgets\OverviewStatsWidget;
use App\Filament\Widgets\RecentMembersWidget;
use App\Filament\Widgets\RegistrationModeWidget;
use App\Files\ImageEdit;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Support\SnsSettingKey;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardWidgetsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        // Counted as a member like any other, but older than every recent-member fixture.
        $this->actingAsAdmin(Member::factory()->administrator()->create(['created_at' => now()->subYears(2)]));
    }

    public function test_dashboard_page_renders_for_admin(): void
    {
        $this->get('/admin')->assertOk();
    }

    public function test_the_mfa_reminder_shows_until_the_administrator_confirms_totp(): void
    {
        $this->assertTrue(MfaReminderWidget::canView());

        $admin = Filament::auth()->user();
        app(EnableTwoFactorAuthentication::class)($admin, force: true);
        $this->assertTrue(MfaReminderWidget::canView(), 'a secret not yet confirmed');

        $admin->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->assertFalse(MfaReminderWidget::canView());
    }

    public function test_an_administrator_without_a_second_factor_is_sent_to_the_settings_hub(): void
    {
        Member::factory()->create()->passkeys()->create(['name' => 'other', 'credential_id' => 'XyZ', 'credential' => []]);

        $this->assertTrue(MfaReminderWidget::canView());
        Livewire::test(MfaReminderWidget::class)
            ->assertSee(__('Your account is not protected by two-factor authentication'))
            ->assertSee(__('Set up a passkey or an authenticator app'))
            ->assertSee('href="'.route('member.config').'"', false)
            ->assertDontSee(__('You have no usable recovery codes'));
    }

    public function test_an_administrator_with_a_passkey_is_prompted_only_while_no_recovery_code_is_left(): void
    {
        $admin = Filament::auth()->user();
        $admin->passkeys()->create(['name' => 'phone', 'credential_id' => 'AbC', 'credential' => []]);

        $this->assertTrue(MfaReminderWidget::canView());
        Livewire::test(MfaReminderWidget::class)
            ->assertSee(__('You have no usable recovery codes'))
            ->assertSee(__('Create recovery codes'))
            ->assertDontSee(__('Your account is not protected by two-factor authentication'));
        config()->set('openpne.surface_mode', 'modern_only');
        Livewire::test(MfaReminderWidget::class)->assertSee('href="'.route('member.config.recovery-codes.edit').'"', false);
        config()->set('openpne.surface_mode', 'classic_only');
        Livewire::test(MfaReminderWidget::class)->assertSee('href="'.e(route('member.config', ['category' => 'recoveryCodes'])).'"', false);

        $admin->forceFill(['two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['only-code-0000']))])->save();
        $this->assertFalse(MfaReminderWidget::canView());
    }

    public function test_a_confirmed_totp_with_every_code_used_brings_the_recovery_prompt_back(): void
    {
        $admin = Filament::auth()->user();
        app(EnableTwoFactorAuthentication::class)($admin, force: true);
        $admin->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode([])),
        ])->save();

        $this->assertTrue(MfaReminderWidget::canView());
        Livewire::test(MfaReminderWidget::class)->assertSee(__('You have no usable recovery codes'));
    }

    public function test_overview_stats_render(): void
    {
        Member::factory()->count(3)->create();
        Diary::factory()->count(2)->create();
        Group::factory()->create();

        Livewire::test(OverviewStatsWidget::class)
            ->assertSuccessful()
            ->assertSee(__('Member count'))
            ->assertSee(__('New members this month'))
            ->assertSee(__('%Diaries% this month'));
    }

    public function test_member_count_leaves_ai_accounts_to_their_own_stat(): void
    {
        $members = Member::factory()->count(3)->create();
        Member::factory()->aiAccount($members->first())->create();

        Livewire::test(OverviewStatsWidget::class)
            ->assertSuccessful()
            ->assertSeeInOrder([__('Member count'), '4', __('AI accounts'), '1', __('New members this month'), '3']);
    }

    public function test_the_ai_stat_is_absent_until_the_site_has_or_offers_one(): void
    {
        Member::factory()->create();
        Livewire::test(OverviewStatsWidget::class)->assertDontSee(__('AI accounts'));

        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        Livewire::test(OverviewStatsWidget::class)->assertSee(__('AI accounts'));
    }

    public function test_the_member_stat_shows_the_cap_seats_invited_and_left(): void
    {
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 10);
        $members = Member::factory()->count(3)->create();
        Member::factory()->aiAccount($members->first())->create();
        RegistrationToken::create(['email' => 'invited@example.com', 'token' => hash('sha256', 'x'), 'created_at' => now()]);

        Livewire::test(OverviewStatsWidget::class)
            ->assertSuccessful()
            ->assertSee('4 / 10')
            ->assertSee(__(':count left', ['count' => 5]))
            ->assertSee(__(':count invited', ['count' => 1]));
    }

    public function test_the_member_stat_says_at_capacity_and_over(): void
    {
        Member::factory()->count(3)->create();

        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 4);
        Livewire::test(OverviewStatsWidget::class)->assertSee(__('At capacity'));

        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 3);
        Livewire::test(OverviewStatsWidget::class)->assertSee(__('Over capacity'));
    }

    public function test_the_ai_stat_counts_against_its_own_cap(): void
    {
        $this->setSnsSetting(SnsSettingKey::AiAccountCapacity, 2);
        Member::factory()->create();
        Member::factory()->aiAccount()->create();

        Livewire::test(OverviewStatsWidget::class)
            ->assertSee('1 / 2')
            ->assertSee(__(':count left', ['count' => 1]));
    }

    public function test_registration_mode_widget_reflects_current_mode(): void
    {
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        Livewire::test(RegistrationModeWidget::class)
            ->assertSuccessful()
            ->assertSee(__('Invite only'));

        // Closed is the state the widget exists to surface; it must render its own label.
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'closed');
        Livewire::test(RegistrationModeWidget::class)
            ->assertSuccessful()
            ->assertSee(__('Registration closed'));
    }

    public function test_active_communities_count_includes_a_fresh_comment_on_an_old_topic(): void
    {
        $since = now()->subDays(30);

        // A community whose only topic is old, but just received a comment — must count as active
        // (the comment bumps the topic's bumped_at).
        $active = Group::factory()->create();
        $oldTopic = GroupTopic::factory()->create([
            'group_id' => $active->getKey(),
            'created_at' => now()->subYear(),
        ]);
        $commenter = Member::factory()->create();
        GroupMember::factory()->create([
            'group_id' => $active->getKey(),
            'member_id' => $commenter->getKey(),
        ]);
        app(CreateTopicComment::class)($commenter, $oldTopic, 'A fresh reply on an old thread.');

        // A community with only an old, untouched topic — must not count.
        $stale = Group::factory()->create();
        GroupTopic::factory()->create([
            'group_id' => $stale->getKey(),
            'created_at' => now()->subYear(),
        ]);
        // An old topic edited today is not activity either.
        $edited = Group::factory()->create();
        $editor = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $edited->getKey(), 'member_id' => $editor->getKey()]);
        $editedTopic = GroupTopic::factory()->create(['group_id' => $edited->getKey(), 'member_id' => $editor->getKey(), 'created_at' => now()->subYear()]);
        app(UpdateTopic::class)($editor, $editedTopic, new GroupTopicFormData('Renamed', $editedTopic->body), ImageEdit::none());

        $this->assertSame(1, OverviewStatsWidget::activeGroupCount($since));
    }

    public function test_recent_members_break_a_shared_second_by_id_descending(): void
    {
        $sameSecond = Member::factory()->count(12)->create(['created_at' => '2026-03-01 12:00:00']);
        $expected = array_slice(array_reverse($sameSecond->modelKeys()), 0, 10);

        Livewire::test(RecentMembersWidget::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords(Member::query()->whereIn('id', $expected)->orderByDesc('id')->get(), inOrder: true)
            ->assertCanNotSeeTableRecords($sameSecond->take(2));
    }

    public function test_recent_members_shows_latest_capped_at_ten(): void
    {
        $recent = Member::factory()->count(10)->create();
        $oldest = Member::factory()->create(['created_at' => now()->subYear()]);

        Livewire::test(RecentMembersWidget::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords($recent)
            ->assertCanNotSeeTableRecords([$oldest]);
    }
}
