<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\TermSettings;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

class TermSettingsRaceTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        $this->openSecondConnection();
        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    /** Another admin resets the term once this save has written its first one, and before it reaches the term. */
    public function test_a_term_another_admin_reset_mid_save_keeps_the_value_this_save_wrote(): void
    {
        DB::table('term_overrides')->insert(['name' => 'nickname', 'locale' => 'ja', 'value' => 'なまえ']);
        $page = Livewire::test(TermSettings::class)->fillForm(['ja__friend' => 'ともだち', 'ja__nickname' => 'ニック']);
        $reset = false;
        DB::listen(function (QueryExecuted $query) use (&$reset): void {
            if ($reset || $query->connectionName !== DB::getDefaultConnection() || ! str_contains($query->sql, 'term_overrides') || str_starts_with($query->sql, 'delete')) {
                return;
            }
            $reset = true;
            $this->onSecondConnection(fn () => DB::table('term_overrides')->where('name', 'nickname')->where('locale', 'ja')->delete());
        });

        $page->call('save')->assertHasNoErrors();

        $this->assertTrue($reset);
        $this->assertDatabaseHas('term_overrides', ['name' => 'nickname', 'locale' => 'ja', 'value' => 'ニック']);
        $this->assertDatabaseHas('term_overrides', ['name' => 'friend', 'locale' => 'ja', 'value' => 'ともだち']);
    }
}
