<?php

namespace App\Upgrade\Verify;

use App\Features\Auth\RegistrationMode;
use App\Support\SnsSettingKey;
use App\Upgrade\Runner\RegistrationModeSelection;
use App\Upgrade\Runner\RunOptions;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The stored registration mode against the one the live source decides. Where the source could not be
 * read the run told the operator to choose, so any mode passes there.
 */
final class RegistrationModeCheck
{
    /**
     * @param  list<string>  $targetTables
     * @param  list<string>  $sourceTables
     * @param  Closure(string, bool, string): void  $record
     */
    public function verify(RunOptions $options, array $targetTables, array $sourceTables, Closure $record): void
    {
        $selection = new RegistrationModeSelection;
        if ($selection->checkpointKeys($targetTables, $sourceTables) === []) {
            return;
        }

        [$expected, $unreadable] = $selection->expected($options->sourcePrefix, $options->sourceDatabase);
        $stored = DB::table('sns_settings')->where('key', SnsSettingKey::RegistrationMode->value)->value('value');

        if ($unreadable !== null && RegistrationMode::tryFrom((string) $stored) !== null) {
            $record('registration_mode', true, "{$stored} (OpenPNE 3's {$unreadable} does not decide it; check it on Settings > Registration settings)");

            return;
        }

        $record('registration_mode', $stored === $expected->value, $stored === $expected->value
            ? "{$stored}, as OpenPNE 3 had it"
            : 'registration is '.($stored ?? 'not set')." where OpenPNE 3 gives {$expected->value} — a mode changed here or in OpenPNE 3 since the upgrade ran differs the same way");
    }
}
