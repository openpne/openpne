<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\SnsBaseSettings;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use App\Support\SurfaceResolver;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The test env resolves an absent surface_mode row to classic_default (phpunit.xml). */
class SurfaceModeSettingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('sns_settings')->where('key', SnsSettingKey::SurfaceMode->value)->delete();
        app(SnsSettingService::class)->clearCache();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    private function action(): TestAction
    {
        return TestAction::make('changeSurfaceMode')->schemaComponent('surface_mode_section', schema: 'content');
    }

    private function storedMode(): ?string
    {
        return DB::table('sns_settings')->where('key', SnsSettingKey::SurfaceMode->value)->value('value');
    }

    public function test_the_section_shows_the_current_mode(): void
    {
        DB::table('sns_settings')->insert(['key' => 'surface_mode', 'value' => 'modern_default']);

        Livewire::test(SnsBaseSettings::class)
            ->assertSee('クラシックとモダン（既定はモダン）')
            ->assertSee('表示モードを変える');
    }

    public function test_switching_writes_the_mode_and_the_site_follows_it(): void
    {
        $this->assertTrue(SurfaceResolver::coexists());

        Livewire::test(SnsBaseSettings::class)
            ->callAction($this->action(), ['surface_mode' => 'modern_only'])
            ->assertHasNoActionErrors()
            ->assertRedirect(SnsBaseSettings::getUrl());

        $this->assertSame('modern_only', $this->storedMode());
        $this->assertFalse(SurfaceResolver::classicAvailable());
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return array_combine(
            array_map(fn (SurfaceMode $m) => $m->value, SurfaceMode::cases()),
            array_map(fn (SurfaceMode $m) => [$m->value], SurfaceMode::cases()),
        );
    }

    #[DataProvider('modes')]
    public function test_the_page_switches_away_from_each_mode_and_back(string $start): void
    {
        DB::table('sns_settings')->insert(['key' => 'surface_mode', 'value' => $start]);
        $away = $start === 'classic_only' ? 'modern_only' : 'classic_only';

        $this->get(SnsBaseSettings::getUrl())->assertOk();
        Livewire::test(SnsBaseSettings::class)->callAction($this->action(), ['surface_mode' => $away]);
        $this->assertSame($away, $this->storedMode());

        $this->get(SnsBaseSettings::getUrl())->assertOk();
        Livewire::test(SnsBaseSettings::class)
            ->mountAction($this->action())
            ->setActionData(['surface_mode' => $start])
            ->callMountedAction();
        $this->assertSame($start, $this->storedMode());
    }

    public function test_the_base_save_never_writes_the_surface_mode(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);

        Livewire::test(SnsBaseSettings::class)->call('save')->assertHasNoErrors();

        $this->assertNull($this->storedMode());
    }

    public function test_choosing_the_current_mode_writes_no_row(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);

        Livewire::test(SnsBaseSettings::class)
            ->callAction($this->action(), ['surface_mode' => 'modern_default']);

        $this->assertNull($this->storedMode());
    }

    public function test_a_dialog_opened_before_another_writer_switched_does_not_undo_it(): void
    {
        DB::table('sns_settings')->insert(['key' => 'surface_mode', 'value' => 'modern_only']);

        $page = Livewire::test(SnsBaseSettings::class)->mountAction($this->action());
        $this->artisan('openpne:surface-mode modern_default')->assertSuccessful();

        $page->setActionData(['surface_mode' => 'classic_default'])->callMountedAction();

        $this->assertSame('modern_default', $this->storedMode());
        // The dialog now compares against the latest mode, so choosing again goes through.
        $page->setActionData(['surface_mode' => 'classic_default'])->callMountedAction();
        $this->assertSame('classic_default', $this->storedMode());
    }

    public function test_a_dialog_opened_with_no_row_does_not_undo_a_first_write_elsewhere(): void
    {
        $page = Livewire::test(SnsBaseSettings::class)->mountAction($this->action());
        $this->artisan('openpne:surface-mode classic_default')->assertSuccessful();
        // Same effective mode as the dialog showed, but the row it read as absent now exists.

        $page->setActionData(['surface_mode' => 'modern_only'])->callMountedAction();

        $this->assertSame('classic_default', $this->storedMode());
    }

    public function test_a_config_change_under_an_absent_row_is_caught(): void
    {
        $page = Livewire::test(SnsBaseSettings::class)->mountAction($this->action());
        config(['openpne.surface_mode' => 'modern_default']);

        $page->setActionData(['surface_mode' => 'modern_only'])->callMountedAction();

        $this->assertNull($this->storedMode());
    }

    public function test_an_explicit_switch_outranks_the_config_default(): void
    {
        Livewire::test(SnsBaseSettings::class)
            ->callAction($this->action(), ['surface_mode' => 'modern_default']);
        config(['openpne.surface_mode' => 'classic_only']);
        app(SnsSettingService::class)->clearCache();

        $this->assertSame(SurfaceMode::ModernDefault, app(SnsSettingService::class)->get(SnsSettingKey::SurfaceMode));
    }

    public function test_an_unknown_missing_or_array_value_is_refused_by_the_field(): void
    {
        foreach (['bogus', null, ['modern_only']] as $value) {
            Livewire::test(SnsBaseSettings::class)
                ->callAction($this->action(), ['surface_mode' => $value])
                ->assertHasActionErrors(['surface_mode']);

            $this->assertNull($this->storedMode());
        }
    }

    /** @return array<string, array{?string}> */
    public static function rowsBeforeTheRace(): array
    {
        return ['a row' => ['modern_only'], 'no row' => [null]];
    }

    /** The other writer lands after the page's own read, just before its write reaches the database. */
    #[DataProvider('rowsBeforeTheRace')]
    public function test_a_switch_landing_between_the_read_and_the_write_is_kept(?string $row): void
    {
        if ($row !== null) {
            DB::table('sns_settings')->insert(['key' => 'surface_mode', 'value' => $row]);
        }
        $page = Livewire::test(SnsBaseSettings::class)->mountAction($this->action())
            ->setActionData(['surface_mode' => 'classic_only']);

        $raced = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$raced): void {
            if ($raced || ! preg_match('/^(update|insert)\b.*sns_settings/i', $query)) {
                return;
            }
            $raced = true;
            app(SnsSettingService::class)->put(SnsSettingKey::SurfaceMode, SurfaceMode::ModernDefault);
        });
        $page->callMountedAction();

        $this->assertTrue($raced);
        $this->assertSame('modern_default', $this->storedMode());
        $this->assertMatchesRegularExpression(
            '/id="content\.surface_mode_section-description"[^>]*>\s*クラシックとモダン（既定はモダン）\s*</u',
            $page->html(),
        );
    }

    /** Through the real update route, so the admin panel's middleware runs on the confirm. */
    private function confirmOverHttp(string $mode, callable $between): TestResponse
    {
        $html = $this->get(SnsBaseSettings::getUrl())->assertOk()->getContent();
        $snapshot = collect(preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m) ? $m[1] : [])
            ->map(fn (string $raw) => html_entity_decode($raw))
            ->first(fn (string $json) => json_decode($json, true)['memo']['name'] === SnsBaseSettings::class);
        $this->assertNotNull($snapshot);

        $mounted = $this->livewireUpdate($snapshot, [], [['path' => '', 'method' => 'mountAction',
            'params' => ['changeSurfaceMode', [], ['schemaComponent' => 'content.surface_mode_section']]]])->assertOk();
        $between();

        return $this->livewireUpdate(
            $mounted->json('components.0.snapshot'),
            ['mountedActions.0.data.surface_mode' => $mode],
            [['path' => '', 'method' => 'callMountedAction', 'params' => []]],
        );
    }

    /** @param  list<array<string, mixed>>  $calls */
    private function livewireUpdate(string $snapshot, array $updates, array $calls): TestResponse
    {
        return $this->postJson(EndpointResolver::updatePath(), [
            '_token' => csrf_token(),
            'components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => $calls]],
        ], ['X-Livewire' => '1', 'Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'cors']);
    }

    public function test_an_administrator_confirms_over_the_update_route(): void
    {
        $this->confirmOverHttp('modern_only', fn () => null)->assertOk();

        $this->assertSame('modern_only', $this->storedMode());
    }

    public function test_a_confirm_after_the_role_is_revoked_is_refused(): void
    {
        $admin = auth('member')->user();
        $this->createAdmin(); // the command keeps the last administrator
        $this->confirmOverHttp('modern_only', function () use ($admin): void {
            $this->artisan('openpne:admin:revoke', ['member' => $admin->getKey()])->assertSuccessful();
            $this->app['auth']->forgetGuards(); // the next request reads the member from the session again
        })->assertForbidden();

        $this->assertNull($this->storedMode());
    }

    public function test_a_confirm_after_the_admin_entry_lapsed_goes_to_the_entry(): void
    {
        $this->confirmOverHttp('modern_only', fn () => $this->travel(config('session.lifetime') + 1)->minutes())
            ->assertRedirect(route('member.admin_entry'));

        $this->assertNull($this->storedMode());
    }

    public function test_the_conditional_write_refuses_once_the_row_moved(): void
    {
        $settings = app(SnsSettingService::class);

        $this->assertTrue($settings->putIfUnchanged(SnsSettingKey::SurfaceMode, null, SurfaceMode::ModernOnly));
        $this->assertFalse($settings->putIfUnchanged(SnsSettingKey::SurfaceMode, null, SurfaceMode::ClassicOnly));
        $this->assertFalse($settings->putIfUnchanged(SnsSettingKey::SurfaceMode, 'modern_default', SurfaceMode::ClassicOnly));
        $this->assertSame('modern_only', $this->storedMode());

        $this->assertTrue($settings->putIfUnchanged(SnsSettingKey::SurfaceMode, 'modern_only', SurfaceMode::ClassicOnly));
        $this->assertSame(SurfaceMode::ClassicOnly, $settings->get(SnsSettingKey::SurfaceMode));
    }
}
