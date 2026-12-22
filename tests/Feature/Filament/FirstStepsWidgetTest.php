<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\Auth\RegistrationMode;
use App\Filament\Pages\InviteMembers;
use App\Filament\Pages\RegistrationSettings;
use App\Filament\Pages\SnsBaseSettings;
use App\Filament\Widgets\FirstStepsWidget;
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

    public function test_a_queue_nothing_works_is_listed(): void
    {
        config(['queue.default' => 'database']);
        $this->assertFalse(FirstStepsWidget::canView());

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'created_at' => 0, 'available_at' => 0]);
        Livewire::test(FirstStepsWidget::class)->assertSee('Nothing is working the queue now');

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 1, 'created_at' => 0, 'available_at' => 0, 'reserved_at' => time()]);
        $this->assertFalse(FirstStepsWidget::canView());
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
