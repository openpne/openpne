<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Models\Diary;
use App\Models\UpgradeState;
use App\Upgrade\Runner\IdSequenceCarryover;
use App\Upgrade\Runner\RunReport;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class IdSequenceCarryoverTest extends UpgradeSqlTestCase
{
    /** @var list<string> */
    private array $out = [];

    protected function sourceTables(): array
    {
        return ['diary'];
    }

    protected function tearDown(): void
    {
        // The counter outlives the rows, and other tests share the table.
        if (DB::connection()->getDriverName() === 'mysql') {
            Diary::query()->delete();
            DB::statement('ALTER TABLE `diaries` AUTO_INCREMENT = 1');
        }

        parent::tearDown();
    }

    public function test_a_new_record_does_not_take_the_id_of_one_deleted_in_openpne3(): void
    {
        $this->leaveSourceAt(5000);

        $this->assertTrue($this->runPass());

        $this->assertSame(5000, Diary::factory()->create()->id);
        $this->assertSame(1, (int) UpgradeState::where('step_key', IdSequenceCarryover::KEY)->value('rows_affected'));
        $this->assertStringContainsString("DONE id_sequence_carryover: 1 tables moved on to the source's next id", implode("\n", $this->out));
    }

    public function test_a_counter_already_past_the_source_is_left_alone(): void
    {
        DB::statement('ALTER TABLE `diaries` AUTO_INCREMENT = 7000');
        $this->leaveSourceAt(5000);

        $this->assertTrue($this->runPass());

        $this->assertSame(7000, Diary::factory()->create()->id);
    }

    public function test_a_source_table_never_written_and_a_completed_checkpoint_change_nothing(): void
    {
        $this->assertTrue($this->runPass());
        $this->assertSame(0, (int) UpgradeState::where('step_key', IdSequenceCarryover::KEY)->value('rows_affected'));

        $this->leaveSourceAt(5000);
        $this->assertTrue($this->runPass());

        $this->assertStringContainsString('already completed', implode("\n", $this->out));
        $this->assertLessThan(5000, Diary::factory()->create()->id);
    }

    public function test_a_run_without_the_source_table_does_not_join(): void
    {
        $this->assertTrue((new IdSequenceCarryover)->run(['diaries'], ['member'], '', null, $this->collector()));

        $this->assertSame([], $this->out);
        $this->assertFalse(UpgradeState::where('step_key', IdSequenceCarryover::KEY)->exists());
    }

    private function leaveSourceAt(int $next): void
    {
        DB::statement("ALTER TABLE `diary` AUTO_INCREMENT = {$next}");
    }

    private function runPass(): bool
    {
        return (new IdSequenceCarryover)->run(['diaries', 'members'], ['diary'], '', null, $this->collector());
    }

    private function collector(): RunReport
    {
        return new RunReport(function (string $line): void {
            $this->out[] = $line;
        });
    }
}
