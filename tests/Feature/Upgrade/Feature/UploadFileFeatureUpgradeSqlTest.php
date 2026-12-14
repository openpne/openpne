<?php

namespace Tests\Feature\Upgrade\Feature;

use App\Services\SnsSettingService;
use App\Support\Feature;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunReport;
use App\Upgrade\Steps\UploadFileFeatureUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class UploadFileFeatureUpgradeSqlTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['gadget', 'plugin'];
    }

    public function test_the_side_banner_gadget_switches_the_unit_on_once(): void
    {
        $this->seedGadget(3, 'sideBannerContents', 'fMenu');
        $this->seedGadget(5, 'sideBannerContents', 'fMenu');
        $this->seedPlugin(UploadFileFeatureUpgrade::PLUGIN, 1);

        $this->runUpgrade();
        app(SnsSettingService::class)->clearCache();

        $this->assertSame(['1'], DB::table('sns_settings')->where('key', 'feature_upload_file_enabled')->pluck('value')->all());
        $this->assertTrue(Feature::UploadFile->enabled());
    }

    public function test_no_plugin_row_counts_as_enabled(): void
    {
        $this->seedGadget(3, 'sideBannerContents', 'fMenu');

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_upload_file_enabled', 'value' => '1']);
    }

    public function test_nothing_is_written_without_the_gadget_or_with_the_plugin_off(): void
    {
        foreach ([
            'plugin switched off' => fn () => [$this->seedGadget(3, 'sideBannerContents', 'fMenu'), $this->seedPlugin(UploadFileFeatureUpgrade::PLUGIN, 0)],
            'no gadget' => fn () => $this->seedPlugin(UploadFileFeatureUpgrade::PLUGIN, 1),
            'another area' => fn () => $this->seedGadget(3, 'top', 'fMenu'),
            'another gadget' => fn () => $this->seedGadget(3, 'sideBannerContents', 'languageSelecterBox'),
            'another plugin off' => fn () => [$this->seedGadget(3, 'sideBannerContents', 'fMenu'), $this->seedPlugin('opDiaryPlugin', 0)],
        ] as $case => $seed) {
            DB::table('gadget')->delete();
            DB::table('plugin')->delete();
            DB::table('sns_settings')->where('key', 'feature_upload_file_enabled')->delete();
            $seed();

            $this->runUpgrade();

            $written = DB::table('sns_settings')->where('key', 'feature_upload_file_enabled')->exists();
            $this->assertSame($case === 'another plugin off', $written, $case);
        }
    }

    public function test_the_dry_run_says_whether_the_page_comes_on(): void
    {
        $lines = [];
        $report = new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, dryRun: true);

        (new UploadFileFeatureUpgrade)->plan('', null, $report);
        $this->seedGadget(3, 'sideBannerContents', 'fMenu');
        (new UploadFileFeatureUpgrade)->plan('', null, $report);

        $this->assertStringStartsWith('PLAN leaves the Files page off', $lines[0]);
        $this->assertStringStartsWith('PLAN would switch the Files page on', $lines[1]);
    }

    private function runUpgrade(): void
    {
        DB::statement((new InsertSelectCompiler)->compile(new UploadFileFeatureUpgrade));
    }

    private function seedGadget(int $id, string $type, string $name): void
    {
        DB::table('gadget')->insert(['id' => $id, 'type' => $type, 'name' => $name, 'sort_order' => $id, 'created_at' => '2018-03-04 12:34:56', 'updated_at' => '2019-06-07 01:02:03']);
    }

    private function seedPlugin(string $name, int $isEnabled): void
    {
        DB::table('plugin')->insert(['name' => $name, 'is_enabled' => $isEnabled, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
    }
}
