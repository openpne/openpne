<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MoveClassicOnlyLogoToClassicLogoFileTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_13_000001_move_classic_only_logo_to_classic_logo_file.php');
    }

    private function value(SnsSettingKey $key): ?string
    {
        $value = DB::table('sns_settings')->where('key', $key->value)->value('value');

        return $value === null ? null : (string) $value;
    }

    private function row(SnsSettingKey $key, string $value): void
    {
        DB::table('sns_settings')->updateOrInsert(['key' => $key->value], ['value' => $value]);
    }

    public function test_a_classic_only_site_moves_its_logo_to_the_classic_header(): void
    {
        $this->row(SnsSettingKey::SurfaceMode, 'classic_only');
        $this->row(SnsSettingKey::BrandLogoFile, 'logo-token');
        // Warm the cache with the old value: the move has to be seen without a restart.
        $this->assertSame('logo-token', app(SnsSettingService::class)->get(SnsSettingKey::BrandLogoFile));

        $this->migration()->up();

        $this->assertSame('logo-token', $this->value(SnsSettingKey::ClassicLogoFile));
        $this->assertSame('', $this->value(SnsSettingKey::BrandLogoFile));
        $this->assertSame('logo-token', app(SnsSettingService::class)->get(SnsSettingKey::ClassicLogoFile));

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame('logo-token', $this->value(SnsSettingKey::ClassicLogoFile));
        $this->assertSame('', $this->value(SnsSettingKey::BrandLogoFile));
    }

    public function test_the_stored_mode_wins_over_the_install_default(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $this->row(SnsSettingKey::SurfaceMode, 'classic_default');
        $this->row(SnsSettingKey::BrandLogoFile, 'logo-token');

        $this->migration()->up();

        $this->assertSame('logo-token', $this->value(SnsSettingKey::BrandLogoFile));
        $this->assertNull($this->value(SnsSettingKey::ClassicLogoFile));
    }

    public function test_without_a_stored_mode_the_install_default_decides(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        DB::table('sns_settings')->where('key', SnsSettingKey::SurfaceMode->value)->delete();
        $this->row(SnsSettingKey::BrandLogoFile, 'logo-token');

        $this->migration()->up();

        $this->assertSame('logo-token', $this->value(SnsSettingKey::ClassicLogoFile));
    }

    public function test_a_classic_logo_already_set_is_kept(): void
    {
        $this->row(SnsSettingKey::SurfaceMode, 'classic_only');
        $this->row(SnsSettingKey::BrandLogoFile, 'logo-token');
        $this->row(SnsSettingKey::ClassicLogoFile, 'classic-token');

        $this->migration()->up();

        $this->assertSame('classic-token', $this->value(SnsSettingKey::ClassicLogoFile));
        $this->assertSame('logo-token', $this->value(SnsSettingKey::BrandLogoFile));
    }

    public function test_a_site_serving_modern_keeps_its_logo_where_it_is(): void
    {
        foreach (['modern_only', 'modern_default', 'classic_default'] as $mode) {
            $this->row(SnsSettingKey::SurfaceMode, $mode);
            $this->row(SnsSettingKey::BrandLogoFile, 'logo-token');

            $this->migration()->up();

            $this->assertSame('logo-token', $this->value(SnsSettingKey::BrandLogoFile), $mode);
            $this->assertNull($this->value(SnsSettingKey::ClassicLogoFile), $mode);
        }
    }

    public function test_a_logo_both_keys_share_is_left_to_the_classic_header_alone(): void
    {
        $this->row(SnsSettingKey::SurfaceMode, 'classic_only');
        $this->row(SnsSettingKey::BrandLogoFile, 'logo-token');
        $this->row(SnsSettingKey::ClassicLogoFile, 'logo-token');

        $this->migration()->up();

        $this->assertSame('logo-token', $this->value(SnsSettingKey::ClassicLogoFile));
        $this->assertSame('', $this->value(SnsSettingKey::BrandLogoFile));
    }

    public function test_a_rerun_clears_the_cache_a_failed_first_run_left_stale(): void
    {
        $this->row(SnsSettingKey::SurfaceMode, 'classic_only');
        $this->row(SnsSettingKey::BrandLogoFile, 'logo-token');
        app(SnsSettingService::class)->get(SnsSettingKey::BrandLogoFile);
        // The rows as the first run committed them, with its cache clear lost.
        $this->row(SnsSettingKey::ClassicLogoFile, 'logo-token');
        $this->row(SnsSettingKey::BrandLogoFile, '');

        $this->migration()->up();

        $this->assertSame('logo-token', app(SnsSettingService::class)->get(SnsSettingKey::ClassicLogoFile));
        $this->assertSame('', app(SnsSettingService::class)->get(SnsSettingKey::BrandLogoFile));
    }

    public function test_the_mode_is_read_from_the_table_not_the_settings_cache(): void
    {
        $this->row(SnsSettingKey::SurfaceMode, 'classic_default');
        app(SnsSettingService::class)->get(SnsSettingKey::SurfaceMode);
        $this->row(SnsSettingKey::SurfaceMode, 'classic_only');
        $this->row(SnsSettingKey::BrandLogoFile, 'logo-token');

        $this->migration()->up();

        $this->assertSame('logo-token', $this->value(SnsSettingKey::ClassicLogoFile));
    }
}
