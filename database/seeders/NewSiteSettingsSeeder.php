<?php

namespace Database\Seeders;

use App\Support\SnsSettingKey;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Settings a new site starts with where an absent row has to mean something else, for the sites that
 * were running before the setting existed (docs/internals/feature-toggles.md, "Storage").
 */
class NewSiteSettingsSeeder extends Seeder
{
    public function run(): void
    {
        // A site migrated without openpne:install may already be in use by the time it is run.
        if (DB::table('members')->exists()) {
            return;
        }

        DB::table('sns_settings')->insertOrIgnore([
            'key' => SnsSettingKey::FeatureBlockEnabled->value,
            'value' => SnsSettingKey::FeatureBlockEnabled->encode(false),
        ]);
    }
}
