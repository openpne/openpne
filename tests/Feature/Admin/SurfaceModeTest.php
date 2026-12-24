<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Auth\AdminEntry;
use App\Models\AdminOperation;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use App\Support\SurfaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SurfaceModeTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/sns-base-settings';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        DB::table('sns_settings')->where('key', SnsSettingKey::SurfaceMode->value)->delete();
        app(SnsSettingService::class)->clearCache();
        $this->actingAsAdmin();
    }

    /** @return array<string, mixed> what the dialog holds, as opened now */
    private function dialog(): array
    {
        $props = [];
        $this->get(self::URL)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->component('base-settings', false)->toArray()['props']['surfaceMode'];
        });

        return $props;
    }

    /** @param  array<string, mixed>|null  $dialog  as it was opened; null opens it now */
    private function switchTo(mixed $mode, ?array $dialog = null): TestResponse
    {
        $dialog ??= $this->dialog();

        return $this->from(self::URL)->put($dialog['url'], ['mode' => $mode, 'stored' => $dialog['stored'], 'current' => $dialog['current']]);
    }

    private function storedMode(): ?string
    {
        return app(SnsSettingService::class)->stored(SnsSettingKey::SurfaceMode);
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return array_map(static fn (SurfaceMode $mode): array => [$mode->value], array_column(SurfaceMode::cases(), null, 'value'));
    }

    #[DataProvider('modes')]
    public function test_the_screen_shows_each_mode_and_switches_away_from_it_and_back(string $start): void
    {
        DB::table('sns_settings')->insert(['key' => 'surface_mode', 'value' => $start]);
        $away = $start === 'classic_only' ? 'modern_only' : 'classic_only';

        $dialog = $this->dialog();
        $this->assertSame($start, $dialog['current']);
        foreach ($dialog['modes'] as $mode) {
            $this->assertSame($mode['value'] === $start, $mode['notes'] === [], $mode['value']);
        }

        $this->switchTo($away)->assertRedirect(self::URL)->assertSessionHas('status');
        $this->assertSame($away, $this->storedMode());
        $this->assertSame($away === 'classic_only', ! SurfaceResolver::modernAvailable());

        $this->switchTo($start)->assertSessionHasNoErrors();
        $this->assertSame($start, $this->storedMode());
        $this->assertSame([['surface_mode'], ['surface_mode']], AdminOperation::query()->pluck('details')->pluck('items')->all());
        $this->assertSame('SnsBaseSettings', AdminOperation::query()->first()->details['screen']);
    }

    public function test_the_save_of_the_settings_never_writes_the_mode(): void
    {
        $this->put(self::URL, ['sns_title' => 'New', 'surface_mode' => 'classic_only'])->assertSessionHasNoErrors();

        $this->assertNull($this->storedMode());
    }

    public function test_the_current_an_unknown_or_no_mode_is_refused(): void
    {
        foreach ([$this->dialog()['current'], 'bogus', null, '', ['modern_only']] as $mode) {
            $this->switchTo($mode)->assertSessionHasErrors('mode');
            $this->assertNull($this->storedMode());
        }
    }

    /** The row's spaces and its blank are part of what the dialog showed. */
    #[TestWith([''])]
    #[TestWith([" classic_only\n"])]
    public function test_a_row_edited_by_hand_can_be_switched_away_from(string $row): void
    {
        DB::table('sns_settings')->insert(['key' => 'surface_mode', 'value' => $row]);
        app(SnsSettingService::class)->clearCache();

        $this->switchTo('modern_only')->assertSessionHasNoErrors();
        $this->assertSame('modern_only', $this->storedMode());
    }

    public function test_a_dialog_opened_before_another_writer_switched_does_not_undo_it(): void
    {
        DB::table('sns_settings')->insert(['key' => 'surface_mode', 'value' => 'modern_only']);
        $dialog = $this->dialog();
        $this->artisan('openpne:surface-mode modern_default')->assertSuccessful();

        $this->switchTo('classic_default', $dialog)->assertRedirect(self::URL)->assertSessionHasErrors('mode');
        $this->assertSame('modern_default', $this->storedMode());

        // The answer brings the mode of now, so choosing again goes through.
        $this->switchTo('classic_default')->assertSessionHasNoErrors();
        $this->assertSame('classic_default', $this->storedMode());
    }

    /** The mode in force is the one the dialog showed, but the row it read as absent now exists. */
    public function test_a_dialog_opened_with_no_row_does_not_undo_a_first_write_elsewhere(): void
    {
        $dialog = $this->dialog();
        $this->assertNull($dialog['stored']);
        $this->artisan('openpne:surface-mode', ['mode' => $dialog['current']])->assertSuccessful();

        $this->switchTo('modern_only', $dialog)->assertSessionHasErrors('mode');

        $this->assertSame($dialog['current'], $this->storedMode());
    }

    public function test_a_config_change_under_an_absent_row_is_caught(): void
    {
        $dialog = $this->dialog();
        config(['openpne.surface_mode' => 'modern_default']);

        $this->switchTo('modern_only', $dialog)->assertSessionHasErrors('mode');

        $this->assertNull($this->storedMode());
    }

    public function test_an_explicit_switch_outranks_the_config_default(): void
    {
        $this->switchTo('modern_default');
        config(['openpne.surface_mode' => 'classic_only']);
        app(SnsSettingService::class)->clearCache();

        $this->assertSame(SurfaceMode::ModernDefault, app(SnsSettingService::class)->get(SnsSettingKey::SurfaceMode));
    }

    /** @return array<string, array{?string}> */
    public static function rowsBeforeTheRace(): array
    {
        return ['a row' => ['modern_only'], 'no row' => [null]];
    }

    /** The other writer lands after the check, just before the write reaches the database. */
    #[DataProvider('rowsBeforeTheRace')]
    public function test_a_switch_landing_between_the_read_and_the_write_is_kept(?string $row): void
    {
        if ($row !== null) {
            DB::table('sns_settings')->insert(['key' => 'surface_mode', 'value' => $row]);
        }
        $dialog = $this->dialog();

        $raced = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$raced): void {
            if ($raced || ! preg_match('/^(update|insert)\b.*sns_settings/i', $query)) {
                return;
            }
            $raced = true;
            app(SnsSettingService::class)->put(SnsSettingKey::SurfaceMode, SurfaceMode::ModernDefault);
        });
        $this->switchTo('classic_only', $dialog)->assertSessionHasErrors('mode');

        $this->assertTrue($raced);
        $this->assertSame('modern_default', $this->storedMode());
        $this->assertSame(0, AdminOperation::query()->count());
    }

    public function test_it_is_refused_once_the_role_is_revoked_and_asks_for_the_entry_once_that_lapsed(): void
    {
        $dialog = $this->dialog();
        session()->forget(AdminEntry::SESSION_KEY);
        $this->put($dialog['url'], ['mode' => 'modern_only', 'stored' => null, 'current' => $dialog['current']], ['X-Inertia' => 'true', 'X-Admin-App' => '1'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', route('member.admin_entry'));

        $admin = auth('member')->user();
        $this->createAdmin(); // the command keeps the last administrator
        $this->artisan('openpne:admin:revoke', ['member' => $admin->getKey()])->assertSuccessful();
        $this->app['auth']->forgetGuards(); // the next request reads the member again
        $this->actingAs($admin->fresh(), 'member');
        $this->switchTo('modern_only', $dialog)->assertForbidden();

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
