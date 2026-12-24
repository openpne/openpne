<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

class SettingsSaveRaceTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        $this->openSecondConnection();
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
        $reset = false;
        DB::listen(function (QueryExecuted $query) use (&$reset): void {
            if ($reset || $query->connectionName !== DB::getDefaultConnection() || ! str_contains($query->sql, 'term_overrides') || str_starts_with($query->sql, 'delete')) {
                return;
            }
            $reset = true;
            $this->onSecondConnection(fn () => DB::table('term_overrides')->where('name', 'nickname')->where('locale', 'ja')->delete());
        });

        $this->put('/admin/term-settings', ['ja__friend' => 'ともだち', 'ja__nickname' => 'ニック'])->assertSessionHasNoErrors();

        $this->assertTrue($reset);
        $this->assertDatabaseHas('term_overrides', ['name' => 'nickname', 'locale' => 'ja', 'value' => 'ニック']);
        $this->assertDatabaseHas('term_overrides', ['name' => 'friend', 'locale' => 'ja', 'value' => 'ともだち']);
    }

    public function test_two_first_saves_of_a_banner_are_both_kept(): void
    {
        DB::table('banners')->delete();
        $made = false;
        DB::listen(function (QueryExecuted $query) use (&$made): void {
            if ($made || $query->connectionName !== DB::getDefaultConnection() || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, '`name` =')) {
                return;
            }
            $made = true;
            $this->onSecondConnection(fn () => DB::table('banners')->insert(['name' => 'top_before', 'is_use_html' => true]));
        });

        $this->put('/admin/banner-settings', ['top_before_markdown' => 'text'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertTrue($made);
        $this->assertDatabaseHas('banners', ['name' => 'top_before', 'is_use_html' => true, 'markdown' => 'text']);
    }
}
