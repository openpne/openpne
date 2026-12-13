<?php

declare(strict_types=1);

use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // A classic_only site could only have set this logo for its Classic header, so it moves there; elsewhere the logo stays Modern's.
    public function up(): void
    {
        $mode = DB::table('sns_settings')->where('key', SnsSettingKey::SurfaceMode->value)->value('value');

        if (SnsSettingKey::SurfaceMode->decode($mode === null ? null : (string) $mode) !== SurfaceMode::ClassicOnly) {
            return;
        }

        $moved = DB::transaction(function (): bool {
            $rows = DB::table('sns_settings')
                ->whereIn('key', [SnsSettingKey::BrandLogoFile->value, SnsSettingKey::ClassicLogoFile->value])
                ->lockForUpdate()
                ->pluck('value', 'key');

            $token = (string) ($rows[SnsSettingKey::BrandLogoFile->value] ?? '');

            if ($token === '' || (string) ($rows[SnsSettingKey::ClassicLogoFile->value] ?? '') !== '') {
                return false;
            }

            DB::table('sns_settings')->updateOrInsert(['key' => SnsSettingKey::ClassicLogoFile->value], ['value' => $token]);
            DB::table('sns_settings')->where('key', SnsSettingKey::BrandLogoFile->value)->update(['value' => '']);

            return true;
        });

        if ($moved) {
            app(SnsSettingService::class)->clearCache();
        }
    }

    // Kept where it moved: the older code reads only brand_logo_file, so a rollback shows no Classic logo until it is set again.
    public function down(): void {}
};
