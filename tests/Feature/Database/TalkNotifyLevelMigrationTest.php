<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\GroupMember;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TalkNotifyLevelMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_muted_room_goes_on_letting_mentions_through_and_the_others_have_no_choice(): void
    {
        [$muted, $audible] = [GroupMember::factory()->create()->getKey(), GroupMember::factory()->create()->getKey()];
        $migration = $this->migration();
        $migration->down();
        DB::table('group_members')->where('id', $muted)->update(['is_talk_muted' => true]);

        $migration->up();
        $migration->up();

        $this->assertSame([$muted => 'mentions', $audible => null], $this->levels());
        $this->assertFalse(Schema::hasColumn('group_members', 'is_talk_muted'));
    }

    public function test_going_back_mutes_every_quieted_room(): void
    {
        foreach ([null, 'all', 'mentions', 'none'] as $level) {
            GroupMember::factory()->create(['talk_notify_level' => $level]);
        }

        $this->migration()->down();
        $this->migration()->down();

        $this->assertSame([false, false, true, true], DB::table('group_members')->orderBy('id')->pluck('is_talk_muted')->map(fn ($muted): bool => (bool) $muted)->all());

        $this->migration()->up();
    }

    public function test_a_run_cut_off_after_the_new_column_resumes(): void
    {
        $id = GroupMember::factory()->create()->getKey();
        $this->migration()->down();
        DB::table('group_members')->where('id', $id)->update(['is_talk_muted' => true]);
        Schema::table('group_members', fn (Blueprint $table) => $table->string('talk_notify_level', 16)->nullable());

        $this->migration()->up();

        $this->assertSame([$id => 'mentions'], $this->levels());
    }

    /** @return array<int, ?string> */
    private function levels(): array
    {
        return DB::table('group_members')->orderBy('id')->pluck('talk_notify_level', 'id')->all();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_24_000007_choose_talk_notifications_by_room.php');
    }
}
