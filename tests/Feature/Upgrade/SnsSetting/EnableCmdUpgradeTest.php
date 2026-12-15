<?php

namespace Tests\Feature\Upgrade\SnsSetting;

use App\Support\SnsSettingKey;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Steps\SnsSettingUpgrade;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/** OpenPNE 3 read enable_cmd through opConfig::get('enable_cmd', 1) and tested it as PHP truthy. */
class EnableCmdUpgradeTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['sns_config', 'plugin'];
    }

    /**
     * @return array<string, array{string|null|false, bool}>
     */
    public static function sources(): array
    {
        return [
            'on' => ['1', true],
            'off' => ['0', false],
            'blank' => ['', false],
            'any other value, which opConfig read as truthy' => ['2', true],
            'NULL, which opConfig read as its default' => [null, true],
            'no row' => [false, true],
        ];
    }

    #[DataProvider('sources')]
    public function test_the_youtube_switch_follows_what_openpne3_showed(string|null|false $value, bool $enabled): void
    {
        if ($value !== false) {
            DB::table('sns_config')->insert(['name' => 'enable_cmd', 'value' => $value]);
        }

        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, [new SnsSettingUpgrade]))->run(new RunOptions));

        $stored = DB::table('sns_settings')->where('key', 'youtube_embed_enabled')->value('value');
        $this->assertNotNull($stored);
        $this->assertSame($enabled, SnsSettingKey::YoutubeEmbedEnabled->decode($stored));
    }
}
