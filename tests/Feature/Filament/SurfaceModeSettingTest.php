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
use Livewire\Livewire;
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

    public function test_an_unknown_missing_or_array_value_writes_nothing(): void
    {
        foreach (['bogus', null, ['modern_only']] as $value) {
            Livewire::test(SnsBaseSettings::class)
                ->callAction($this->action(), ['surface_mode' => $value]);

            $this->assertNull($this->storedMode());
        }
    }

    public function test_a_member_without_the_administrator_role_cannot_open_the_page(): void
    {
        $this->signOutAdmin();
        $this->actingAs(Member::factory()->create());

        $this->get(SnsBaseSettings::getUrl())->assertForbidden();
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
