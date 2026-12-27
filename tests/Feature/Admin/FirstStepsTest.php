<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Dashboard\Dashboard;
use App\Admin\Groups\GroupListScreen;
use App\Admin\Members\InviteMembers;
use App\Admin\Settings\Screens\RegistrationSettings;
use App\Admin\Settings\Screens\SnsBaseSettings;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\RegistrationMode;
use App\Features\Group\Actions\CreateDefaultGroup;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Http\Middleware\SetLocale;
use App\Models\AdminOperation;
use App\Models\Group;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class FirstStepsTest extends TestCase
{
    use RefreshDatabase;

    private const ALONE = 'You are the only member so far';

    private const EVERYONE = 'that everyone joins on registering';

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = Member::factory()->administrator()->create();
        $this->actingAsAdmin($this->admin);
        $this->session([SetLocale::ADMIN_SESSION_KEY => 'en']);
        // A site with nothing left to do; each test takes one thing away.
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://sns.site.test',
            'app.name' => 'Harbor',
            'openpne.security.force_https' => true,
            'mail.default' => 'smtp',
            'mail.from.address' => 'sns@site.test',
        ]);
        Member::factory()->create();
    }

    public function test_it_is_gone_once_nothing_is_left(): void
    {
        $this->assertSame([], $this->steps());
    }

    public function test_a_new_site_lists_what_nobody_has_set_with_the_screen_that_sets_it(): void
    {
        config(['app.name' => 'OpenPNE', 'mail.default' => 'log', 'mail.from.address' => 'hello@example.com']);

        $steps = $this->steps();

        $this->assertCount(3, $steps);
        $this->assertStringContainsString('Mail is', $steps[0]['text']);
        $this->assertNull($steps[0]['screen']);
        $this->assertStringContainsString('The site still has its initial name, OpenPNE', $steps[1]['text']);
        $this->assertSame(SnsBaseSettings::getUrl(), $steps[1]['screen']['url']);
        $this->assertStringContainsString('Mail has no sender address of the site', $steps[2]['text']);
        $this->assertSame([true, false, false], array_column($steps, 'onServer'));

        $this->session([SetLocale::ADMIN_SESSION_KEY => 'ja']);
        $this->assertStringContainsString('サイトの名前が、最初の OpenPNE のままです。', $this->steps()[1]['text']);
    }

    public function test_saving_the_basic_settings_ends_their_steps(): void
    {
        config(['app.name' => 'OpenPNE', 'mail.from.address' => 'hello@example.com']);
        $this->assertCount(2, $this->steps());

        $this->put(SnsBaseSettings::getUrl(), [SnsSettingKey::SnsName->value => 'Harbor', SnsSettingKey::AdminMailAddress->value => 'owner@site.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame([], $this->steps());
    }

    public function test_a_queue_with_jobs_left_waiting_is_listed(): void
    {
        config(['queue.default' => 'database']);
        $this->assertSame([], $this->steps());

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'created_at' => 0, 'available_at' => 0]);
        $this->assertTrue($this->assertStep('waited in the queue longer than ten minutes: 1.')['onServer']);
    }

    public function test_a_lone_administrator_is_sent_to_invite_or_to_the_mode_that_forbids_it(): void
    {
        $this->leaveTheAdministratorAlone();
        Member::factory()->aiAccount($this->admin)->create();

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, RegistrationMode::Invite->value);
        $this->assertSame(InviteMembers::getUrl(), $this->assertStep(self::ALONE)['screen']['url']);

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, RegistrationMode::Closed->value);
        $this->assertSame(RegistrationSettings::getUrl(), $this->assertStep(self::ALONE)['screen']['url']);
    }

    private function leaveTheAdministratorAlone(): void
    {
        Member::query()->whereKeyNot($this->admin->getKey())->delete();
    }

    public function test_a_lone_administrator_creates_the_group_everyone_joins_from_the_dashboard(): void
    {
        $this->leaveTheAdministratorAlone();

        [$everyone, $alone] = $this->steps();
        $this->assertStringContainsString(self::EVERYONE, $everyone['text']);
        $this->assertTrue($everyone['createsGroup']);
        $this->assertStringContainsString(self::ALONE, $alone['text']);
        $this->assertSame([false, false], [$everyone['onServer'], $alone['onServer']]);

        $this->create('Harbor square')->assertRedirect(Dashboard::getUrl())->assertSessionHas('status');

        $this->assertStringContainsString(self::ALONE, $this->steps()[0]['text']);

        $group = Group::query()->sole();
        $this->assertSame(['Harbor square', true, JoinPolicy::Open], [$group->name, $group->is_default, $group->register_policy]);
        $this->assertSame([[$this->admin->getKey(), GroupRole::Admin]], $group->members->map(fn ($row) => [(int) $row->member_id, $row->role])->all());
        $this->assertSame(1, AdminOperation::query()->where('operation', AdminOperationType::GroupMadeDefault)->where('subject_id', $group->getKey())->count());
    }

    public function test_a_member_who_registered_while_the_dialog_was_open_is_in_the_group_too(): void
    {
        $first = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($first)->create();
        Group::factory()->create(['name' => 'Tea']);
        $this->assertSame([], $this->steps());

        $this->create('Harbor square')->assertSessionHas('status');

        $members = Group::query()->where('is_default', true)->sole()->members()->pluck('member_id');
        $this->assertContains($first->getKey(), $members);
        $this->assertNotContains($aiAccount->getKey(), $members);
    }

    public function test_an_open_dialog_makes_no_second_default_group_and_none_while_groups_are_off(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $this->create('Harbor square')->assertRedirect(Dashboard::getUrl())->assertSessionMissing('status');
        $this->assertSame(0, Group::query()->count());

        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, true);
        $this->assertNotNull(app(CreateDefaultGroup::class)($this->admin, 'Tea'));
        $this->create('Harbor square')->assertRedirect(Dashboard::getUrl())->assertSessionMissing('status');
        $this->assertNull(app(CreateDefaultGroup::class)($this->admin, 'Harbor square'));
        $this->assertSame(['Tea'], Group::query()->pluck('name')->all());
    }

    public function test_the_groups_name_is_checked_as_on_its_own_form(): void
    {
        Group::factory()->create(['name' => 'Tea']);

        foreach (['', '   ', 'Tea', str_repeat('a', 65)] as $name) {
            $this->create($name)->assertSessionHasErrors('name');
        }

        $this->assertSame(1, Group::query()->count());
    }

    public function test_the_group_everyone_joins_is_asked_for_only_while_it_can_still_be_the_first_thing(): void
    {
        // A second member is there, as on a site moved from OpenPNE 3.
        $this->assertSame([], $this->steps());

        $this->leaveTheAdministratorAlone();
        $group = Group::factory()->create();
        $step = $this->assertStep(self::EVERYONE);
        $this->assertSame(GroupListScreen::getUrl(), $step['screen']['url']);
        $this->assertFalse($step['createsGroup']);

        $group->update(['is_default' => true]);
        $this->assertCount(1, $this->steps());
        $this->assertStep(self::ALONE);

        $group->delete();
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $this->assertCount(1, $this->steps());
        $this->assertStep(self::ALONE);
    }

    public function test_production_settings_are_listed_except_on_a_developer_s_own_machine(): void
    {
        config(['app.env' => 'local', 'app.debug' => true, 'app.url' => 'http://localhost', 'openpne.security.force_https' => false]);

        $this->assertStep('APP_ENV is local', 'http://sns.site.test/admin');
        $this->assertStep('APP_DEBUG is on', 'http://sns.site.test/admin');
        $this->assertStep('APP_URL is http://localhost', 'http://sns.site.test/admin');
        $this->assertSame([], $this->steps('http://localhost/admin'));
    }

    public function test_an_app_url_that_does_not_work_is_listed_and_a_deliberate_http_one_is_not(): void
    {
        config(['app.url' => 'http://sns.site.test']);
        $this->assertStep('APP_URL is http://sns.site.test: set it in .env');

        config(['openpne.security.force_https' => false]);
        $this->assertSame([], $this->steps());

        config(['app.url' => 'http://localhost']);
        $this->assertStep('APP_URL is http://localhost');

        config(['app.url' => 'http://sns.site.test/sub']);
        $this->assertStep('APP_URL is http://sns.site.test/sub');
    }

    /** @return list<array{text: string, screen: array{url: string}|null, createsGroup: bool, onServer: bool}> */
    private function steps(string $url = '/admin'): array
    {
        return $this->get($url)->assertOk()->inertiaProps('steps');
    }

    /** @return array{text: string, screen: array{url: string}|null, createsGroup: bool, onServer: bool} */
    private function assertStep(string $text, string $url = '/admin'): array
    {
        $steps = $this->steps($url);
        $step = array_find($steps, fn (array $step): bool => str_contains($step['text'], $text));
        $this->assertNotNull($step, $text.' in '.json_encode($steps));

        return $step;
    }

    private function create(string $name): TestResponse
    {
        return $this->post(route('admin.dashboard.default_group'), ['name' => $name]);
    }
}
