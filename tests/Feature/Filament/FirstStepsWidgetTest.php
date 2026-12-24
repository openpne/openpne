<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Admin\Settings\Screens\RegistrationSettings;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\RegistrationMode;
use App\Features\Group\Actions\CreateDefaultGroup;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Filament\Pages\InviteMembers;
use App\Filament\Pages\SnsBaseSettings;
use App\Filament\Resources\Groups\GroupResource;
use App\Filament\Widgets\FirstStepsWidget;
use App\Models\AdminOperation;
use App\Models\Group;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class FirstStepsWidgetTest extends TestCase
{
    use RefreshDatabase;

    private const ALONE = 'You are the only member so far';

    private const EVERYONE = 'that everyone joins on registering';

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin(Member::factory()->administrator()->create());
        $this->app->setLocale('en');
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
        $this->assertFalse(FirstStepsWidget::canView());
    }

    public function test_a_new_site_lists_what_nobody_has_set_with_the_screen_that_sets_it(): void
    {
        config(['app.name' => 'OpenPNE', 'mail.default' => 'log', 'mail.from.address' => 'hello@example.com']);

        $this->assertTrue(FirstStepsWidget::canView());
        Livewire::test(FirstStepsWidget::class)
            ->assertSeeInOrder(['Mail is', 'The site still has its initial name, OpenPNE', 'Mail has no sender address of the site'])
            ->assertSee('href="'.SnsBaseSettings::getUrl().'"', false)
            ->assertDontSee(self::ALONE);

        $this->app->setLocale('ja');
        Livewire::test(FirstStepsWidget::class)->assertSee('サイトの名前が、最初の OpenPNE のままです。');
    }

    public function test_saving_the_basic_settings_ends_their_steps(): void
    {
        config(['app.name' => 'OpenPNE', 'mail.from.address' => 'hello@example.com']);
        $this->assertCount(2, FirstStepsWidget::steps());

        Livewire::test(SnsBaseSettings::class)
            ->fillForm([SnsSettingKey::SnsName->value => 'Harbor', SnsSettingKey::AdminMailAddress->value => 'owner@site.test'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([], FirstStepsWidget::steps());
    }

    public function test_a_queue_with_jobs_left_waiting_is_listed(): void
    {
        config(['queue.default' => 'database']);
        $this->assertFalse(FirstStepsWidget::canView());

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'created_at' => 0, 'available_at' => 0]);
        Livewire::test(FirstStepsWidget::class)->assertSee('waited in the queue longer than ten minutes: 1.');
    }

    public function test_a_lone_administrator_is_sent_to_invite_or_to_the_mode_that_forbids_it(): void
    {
        Member::query()->whereKeyNot(Filament::auth()->id())->delete();
        Member::factory()->aiAccount(Filament::auth()->user())->create();

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, RegistrationMode::Invite->value);
        Livewire::test(FirstStepsWidget::class)->assertSee(self::ALONE)->assertSee('href="'.InviteMembers::getUrl().'"', false);

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, RegistrationMode::Closed->value);
        Livewire::test(FirstStepsWidget::class)->assertSee(self::ALONE)->assertSee('href="'.RegistrationSettings::getUrl().'"', false);
    }

    private function leaveTheAdministratorAlone(): void
    {
        Member::query()->whereKeyNot(Filament::auth()->id())->delete();
    }

    public function test_a_lone_administrator_creates_the_group_everyone_joins_from_the_dashboard(): void
    {
        $this->leaveTheAdministratorAlone();

        Livewire::test(FirstStepsWidget::class)
            ->assertSeeInOrder([self::EVERYONE, self::ALONE])
            ->callAction('createDefaultGroup', ['name' => 'Harbor square'])
            ->assertNotified()
            ->assertDontSee(self::EVERYONE)
            ->assertSee(self::ALONE);

        $group = Group::query()->sole();
        $this->assertSame(['Harbor square', true, JoinPolicy::Open], [$group->name, $group->is_default, $group->register_policy]);
        $this->assertSame([[(int) Filament::auth()->id(), GroupRole::Admin]], $group->members->map(fn ($row) => [(int) $row->member_id, $row->role])->all());
        $this->assertSame(1, AdminOperation::query()->where('operation', AdminOperationType::GroupMadeDefault)->where('subject_id', $group->getKey())->count());
    }

    public function test_a_member_who_registered_while_the_dialog_was_open_is_in_the_group_too(): void
    {
        $this->leaveTheAdministratorAlone();
        $dialog = Livewire::test(FirstStepsWidget::class)->mountAction('createDefaultGroup')->fillForm(['name' => 'Harbor square']);
        $first = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($first)->create();
        Group::factory()->create(['name' => 'Tea']);
        $this->assertFalse(FirstStepsWidget::canView());

        $dialog->callMountedAction()->assertOk()->assertNotified()->assertDontSee('Still to do on this site');

        $members = Group::query()->where('is_default', true)->sole()->members()->pluck('member_id');
        $this->assertContains($first->getKey(), $members);
        $this->assertNotContains($aiAccount->getKey(), $members);
    }

    public function test_an_open_dialog_makes_no_second_default_group_and_none_while_groups_are_off(): void
    {
        $this->leaveTheAdministratorAlone();
        $dialog = Livewire::test(FirstStepsWidget::class)->mountAction('createDefaultGroup')->fillForm(['name' => 'Harbor square']);
        $offDialog = Livewire::test(FirstStepsWidget::class)->mountAction('createDefaultGroup')->fillForm(['name' => 'Harbor square']);

        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $offDialog->callMountedAction();
        $this->assertSame(0, Group::query()->count());

        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, true);
        $this->assertNotNull(app(CreateDefaultGroup::class)(Filament::auth()->user(), 'Tea'));
        $dialog->callMountedAction();
        $this->assertNull(app(CreateDefaultGroup::class)(Filament::auth()->user(), 'Harbor square'));
        $this->assertSame(['Tea'], Group::query()->pluck('name')->all());
    }

    public function test_the_group_everyone_joins_is_asked_for_only_while_it_can_still_be_the_first_thing(): void
    {
        // A second member is there, as on a site moved from OpenPNE 3.
        $this->assertFalse(FirstStepsWidget::canView());

        $this->leaveTheAdministratorAlone();
        $group = Group::factory()->create();
        Livewire::test(FirstStepsWidget::class)
            ->assertSee(self::EVERYONE)
            ->assertSee('href="'.GroupResource::getUrl().'"', false)
            ->assertDontSee('Create a');

        $group->update(['is_default' => true]);
        Livewire::test(FirstStepsWidget::class)->assertDontSee(self::EVERYONE)->assertSee(self::ALONE);

        $group->delete();
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        Livewire::test(FirstStepsWidget::class)->assertDontSee(self::EVERYONE)->assertSee(self::ALONE);
    }

    public function test_production_settings_are_listed_except_on_a_developer_s_own_machine(): void
    {
        config(['app.env' => 'local', 'app.debug' => true, 'app.url' => 'http://localhost', 'openpne.security.force_https' => false]);

        $this->get('http://sns.site.test/admin')->assertOk()->assertSee('APP_ENV is local')->assertSee('APP_DEBUG is on')->assertSee('APP_URL is http://localhost');
        $this->get('http://localhost/admin')->assertOk()->assertDontSee('APP_ENV is local')->assertDontSee('APP_DEBUG is on')->assertDontSee('APP_URL is');
    }

    public function test_an_app_url_that_does_not_work_is_listed_and_a_deliberate_http_one_is_not(): void
    {
        config(['app.url' => 'http://sns.site.test']);
        Livewire::test(FirstStepsWidget::class)->assertSee('APP_URL is http://sns.site.test');

        config(['openpne.security.force_https' => false]);
        $this->assertFalse(FirstStepsWidget::canView());

        config(['app.url' => 'http://localhost']);
        Livewire::test(FirstStepsWidget::class)->assertSee('APP_URL is http://localhost');

        config(['app.url' => 'http://sns.site.test/sub']);
        Livewire::test(FirstStepsWidget::class)->assertSee('APP_URL is http://sns.site.test/sub');
    }
}
