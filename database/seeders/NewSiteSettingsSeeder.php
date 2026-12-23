<?php

namespace Database\Seeders;

use App\Support\SnsSettingKey;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Settings a new site starts with where an absent row has to mean something else, for the sites that
 * were running before the setting existed (docs/internals/feature-toggles.md, "Storage";
 * docs/internals/notifications.md, "The per-member catalog").
 */
class NewSiteSettingsSeeder extends Seeder
{
    public function run(): void
    {
        // A site migrated without openpne:install may already be in use by the time it is run.
        if (DB::table('members')->exists()) {
            return;
        }

        $off = [SnsSettingKey::FeatureBlockEnabled, SnsSettingKey::TimelineNewPostMailDefault, SnsSettingKey::DiaryNewPostMailDefault];

        DB::table('sns_settings')->insertOrIgnore(array_map(
            static fn (SnsSettingKey $key): array => ['key' => $key->value, 'value' => $key->encode(false)],
            $off,
        ));
    }
}
