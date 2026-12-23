<?php

namespace Tests\Feature\Upgrade\Gadget;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\SmartphoneAreaPreflight;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Steps\GadgetConfigUpgrade;
use App\Upgrade\Steps\GadgetUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class SmartphoneAreaPreflightTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['gadget', 'gadget_config', 'navigation', 'plugin'];
    }

    public function test_the_dry_run_names_the_areas_with_content_by_screen(): void
    {
        $this->seedGadget(1, 'smartphoneFooterContents', 'freeArea', ['<script>a()</script>']);
        $this->seedGadget(2, 'smartphoneFooterContents', 'freeArea', ['<p>old</p>', '<p>new</p>']);
        $this->seedGadget(3, 'smartphoneLoginContents', 'freeArea', ['<p>Hi</p>']);

        $message = 'W-SMARTPHONE-FREE-AREA: '.SmartphoneAreaPreflight::message(['smartphoneFooterContents' => [1, 2], 'smartphoneLoginContents' => [3]]);
        $this->assertStringContainsString('3 free area(s)', $message);
        $this->assertStringContainsString('2 on the footer of every page (smartphoneFooterContents, #1, #2); 1 on the login page (smartphoneLoginContents, #3)', $message);

        $lines = [];
        (new UpgradeRunner(new InsertSelectCompiler, [new GadgetUpgrade, new GadgetConfigUpgrade]))->run(new RunOptions(dryRun: true), function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $this->assertContains("WARN {$message}", $lines);
    }

    public function test_the_stock_boxes_the_home_and_an_emptied_area_are_not_reported(): void
    {
        $this->seedGadget(1, 'smartphoneProfileContents', 'profileListBox', []);
        $this->seedGadget(2, 'smartphoneContents', 'freeArea', ['<p>Home</p>']);
        $this->seedGadget(3, 'contents', 'freeArea', ['<p>PC</p>']);
        $this->seedGadget(4, 'smartphoneCommunityContents', 'freeArea', ['<p>old</p>', ' ']);
        $this->seedGadget(5, 'smartphoneCommunityContents', 'freeArea', []);
        $this->seedGadget(6, 'smartphoneLoginContents', 'freeArea', ["\r\n\t \n"]);
        $this->seedGadget(7, 'smartphoneLoginContents', 'freeArea', ["\u{3000}\r\n\u{3000}"]);
        $this->seedGadget(8, 'smartphoneLoginContents', 'freeArea', ["&nbsp;\u{A0}\u{200B}"]);

        $this->assertSame([], (new SmartphoneAreaPreflight)->inspect('', null)->warnings);
    }

    /** @param list<string> $values rows of the `value` config, the last the one OpenPNE 3 shows */
    private function seedGadget(int $id, string $type, string $name, array $values): void
    {
        $stamps = ['created_at' => '2018-03-04 12:34:56', 'updated_at' => '2018-03-04 12:34:56'];
        DB::table('gadget')->insert(['id' => $id, 'type' => $type, 'name' => $name, 'sort_order' => $id] + $stamps);
        foreach ($values as $value) {
            DB::table('gadget_config')->insert(['gadget_id' => $id, 'name' => 'value', 'value' => $value] + $stamps);
        }
    }
}
