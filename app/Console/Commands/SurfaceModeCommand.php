<?php

namespace App\Console\Commands;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Illuminate\Console\Command;

/** See docs/internals/feature-modules.md, "Surface selection". */
class SurfaceModeCommand extends Command
{
    protected $signature = 'openpne:surface-mode {mode? : modern_only|classic_only|classic_default|modern_default}';

    protected $description = 'Show or set the install surface mode (Classic / Modern)';

    public function handle(SnsSettingService $settings): int
    {
        $arg = $this->argument('mode');

        if ($arg === null) {
            $this->line('Surface mode: '.$settings->get(SnsSettingKey::SurfaceMode)->value);

            return self::SUCCESS;
        }

        $mode = SurfaceMode::tryFrom(trim((string) $arg));
        if ($mode === null) {
            $allowed = implode('|', array_map(static fn (SurfaceMode $m): string => $m->value, SurfaceMode::cases()));
            $this->error("Invalid surface mode [{$arg}]. Expected one of: {$allowed}.");

            return self::FAILURE;
        }

        // Unconditional, a same-value call included: a row written before the upgrade is what keeps its stamp off.
        $before = SettingsSnapshot::ofSettings([SnsSettingKey::SurfaceMode]);
        $settings->put(SnsSettingKey::SurfaceMode, $mode);
        $before->record(null, null);

        $this->info("Surface mode set to {$mode->value}.");

        return self::SUCCESS;
    }
}
