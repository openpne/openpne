<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Dashboard\Dashboard;
use App\Admin\Dashboard\Statistics;
use App\Features\GroupTopic\Actions\CreateTopicComment;
use App\Features\GroupTopic\Actions\UpdateTopic;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Files\ImageEdit;
use App\Http\Middleware\SetLocale;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Counted as a member like any other, but older than every recent-member fixture.
        $this->admin = Member::factory()->administrator()->create(['created_at' => now()->subYears(2)]);
        $this->actingAsAdmin($this->admin);
        $this->session([SetLocale::ADMIN_SESSION_KEY => app()->getLocale()]);
    }

    public function test_the_panel_opens_with_the_dashboard_which_heads_the_sidebar(): void
    {
        $this->get('/admin')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('dashboard', false)
            ->where('navigation.1', fn ($group): bool => $group['label'] === null && $group['items'][0]['url'] === Dashboard::getUrl() && $group['items'][0]['inApp']));
    }

    public function test_the_mfa_reminder_shows_until_the_administrator_confirms_totp(): void
    {
        $this->assertSame(['lacks' => 'factor', 'url' => route('member.config')], $this->prop('secondFactor'));

        app(EnableTwoFactorAuthentication::class)($this->admin, force: true);
        $this->assertSame('factor', $this->prop('secondFactor')['lacks'], 'a secret not yet confirmed');

        $this->admin->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->assertNull($this->prop('secondFactor'));
    }

    public function test_another_members_passkey_is_not_the_administrators(): void
    {
        Member::factory()->create()->passkeys()->create(['name' => 'other', 'credential_id' => 'XyZ', 'credential' => []]);

        $this->assertSame('factor', $this->prop('secondFactor')['lacks']);
    }

    public function test_an_administrator_with_a_passkey_is_prompted_only_while_no_recovery_code_is_left(): void
    {
        $this->admin->passkeys()->create(['name' => 'phone', 'credential_id' => 'AbC', 'credential' => []]);

        config()->set('openpne.surface_mode', 'modern_only');
        $this->assertSame(['lacks' => 'recovery-codes', 'url' => route('member.config.recovery-codes.edit')], $this->prop('secondFactor'));
        config()->set('openpne.surface_mode', 'classic_only');
        $this->assertSame(['lacks' => 'recovery-codes', 'url' => route('member.config', ['category' => 'recoveryCodes'])], $this->prop('secondFactor'));

        $this->admin->forceFill(['two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['only-code-0000']))])->save();
        $this->assertNull($this->prop('secondFactor'));
    }

    public function test_a_confirmed_totp_with_every_code_used_brings_the_recovery_prompt_back(): void
    {
        app(EnableTwoFactorAuthentication::class)($this->admin, force: true);
        $this->admin->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode([])),
        ])->save();

        $this->assertSame('recovery-codes', $this->prop('secondFactor')['lacks']);
    }

    public function test_the_statistics_count_the_site(): void
    {
        Member::factory()->count(3)->create();
        Diary::factory()->count(2)->create(['member_id' => $this->admin->getKey()]);
        Diary::factory()->create(['member_id' => $this->admin->getKey(), 'created_at' => now()->startOfMonth()->subDay()]);
        Group::factory()->create(['created_at' => now()->subYear()]);

        $this->assertSame('4', $this->statistic(__('Member count'))['value']);
        $this->assertSame(['3', '+3 '.__('vs last month')], array_slice(array_values($this->statistic(__('New members this month'))), 1, 2));
        $this->assertSame(['2', '+1 '.__('vs last month')], array_slice(array_values($this->statistic(__('%Diaries% this month'))), 1, 2));
        $this->assertSame('1', $this->statistic(__('%Communities%'))['value']);
    }

    public function test_member_count_leaves_ai_accounts_to_their_own_stat(): void
    {
        $members = Member::factory()->count(3)->create();
        Member::factory()->aiAccount($members->first())->create();

        $this->assertSame('4', $this->statistic(__('Member count'))['value']);
        $this->assertSame('1', $this->statistic(__('AI accounts'))['value']);
        $this->assertSame('3', $this->statistic(__('New members this month'))['value']);
    }

    public function test_the_ai_stat_is_absent_until_the_site_has_or_offers_one(): void
    {
        $this->assertNull($this->statistic(__('AI accounts')));

        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->assertSame('0', $this->statistic(__('AI accounts'))['value']);
    }

    public function test_the_member_stat_shows_the_cap_seats_invited_and_left(): void
    {
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 10);
        $members = Member::factory()->count(3)->create();
        Member::factory()->aiAccount($members->first())->create();
        RegistrationToken::create(['email' => 'invited@example.com', 'token' => hash('sha256', 'x'), 'created_at' => now()]);

        $statistic = $this->statistic(__('Member count'));
        $this->assertSame('4 / 10', $statistic['value']);
        $this->assertSame(__(':count left', ['count' => 5]).' · '.__('1 invited'), $statistic['note']);
    }

    public function test_the_member_stat_says_at_capacity_and_over(): void
    {
        Member::factory()->count(3)->create();

        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 4);
        $this->assertStringContainsString(__('At capacity'), $this->statistic(__('Member count'))['note']);

        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 3);
        $statistic = $this->statistic(__('Member count'));
        $this->assertStringContainsString(__('Over capacity'), $statistic['note']);
        $this->assertSame('bad', $statistic['tone']);
    }

    public function test_the_ai_stat_counts_against_its_own_cap(): void
    {
        $this->setSnsSetting(SnsSettingKey::AiAccountCapacity, 2);
        Member::factory()->aiAccount()->create();

        $statistic = $this->statistic(__('AI accounts'));
        $this->assertSame(['1 / 2', __('1 left')], [$statistic['value'], $statistic['note']]);
    }

    public function test_a_closed_registration_stands_out(): void
    {
        $label = SnsSettingKey::RegistrationMode->label();

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->assertSame([__('Invite only'), null], [$this->statistic($label)['value'], $this->statistic($label)['tone']]);

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'closed');
        $this->assertSame([__('Registration closed'), 'bad'], [$this->statistic($label)['value'], $this->statistic($label)['tone']]);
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

        $this->assertSame(1, Statistics::activeGroupCount($since));
    }

    public function test_active_communities_count_talk_once_per_group(): void
    {
        $talking = Group::factory()->create();
        GroupMessage::factory()->count(2)->create(['group_id' => $talking->getKey()]);
        GroupTopic::factory()->create(['group_id' => $talking->getKey()]);
        GroupMessage::factory()->create(['group_id' => Group::factory()->create()->getKey(), 'created_at' => now()->subDays(29)]);
        GroupMessage::factory()->create(['group_id' => Group::factory()->create()->getKey(), 'created_at' => now()->subDays(31)]);

        $this->assertSame(2, Statistics::activeGroupCount(now()->subDays(30)));
    }

    public function test_recent_members_break_a_shared_second_by_id_descending(): void
    {
        $sameSecond = Member::factory()->count(12)->create(['created_at' => '2026-03-01 12:00:00']);
        $expected = array_slice(array_reverse($sameSecond->modelKeys()), 0, 10);

        $this->assertSame($expected, array_column($this->prop('recentMembers'), 'id'));
    }

    public function test_recent_members_shows_latest_capped_at_ten(): void
    {
        $recent = Member::factory()->count(10)->create();
        Member::factory()->create(['created_at' => now()->subYear()]);

        $this->assertEqualsCanonicalizing($recent->modelKeys(), array_column($this->prop('recentMembers'), 'id'));
    }

    private function prop(string $name): mixed
    {
        return $this->get('/admin')->assertOk()->inertiaProps($name);
    }

    /** @return array{label: string, value: string, note: string|null, tone: string|null}|null */
    private function statistic(string $label): ?array
    {
        return array_find($this->prop('statistics'), fn (array $statistic): bool => $statistic['label'] === $label);
    }
}
