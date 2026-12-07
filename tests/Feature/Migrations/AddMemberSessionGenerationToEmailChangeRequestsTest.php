<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Models\Member;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * DatabaseMigrations rather than RefreshDatabase: the migration's DDL commits on MySQL, and the next
 * test needs the stock schema back.
 */
class AddMemberSessionGenerationToEmailChangeRequestsTest extends TestCase
{
    use DatabaseMigrations;

    public function test_a_change_in_flight_takes_its_members_current_generation(): void
    {
        [$revoked, $untouched] = Member::factory()->count(2)->create()->all();
        $revoked->forceFill(['session_generation' => 3])->save();
        $migration = $this->migration();
        $migration->down();
        foreach ([$revoked, $untouched] as $member) {
            DB::table('email_change_requests')->insert([
                'member_id' => $member->getKey(), 'new_email' => 'pending'.$member->getKey().'@example.com',
                'token' => hash('sha256', 'token'.$member->getKey()), 'created_at' => now(),
            ]);
        }

        $migration->up();

        $this->assertSame(
            [$revoked->getKey() => 3, $untouched->getKey() => 0],
            DB::table('email_change_requests')->pluck('member_session_generation', 'member_id')->map(fn ($value): int => (int) $value)->all(),
        );
    }

    public function test_a_banned_members_change_in_flight_goes(): void
    {
        [$banned, $bannedOtherwise, $active] = Member::factory()->count(3)->create()->all();
        DB::table('members')->where('id', $banned->getKey())->update(['is_login_rejected' => 1, 'session_generation' => 1]);
        // A stored value other than 1 the boolean cast still reads as banned.
        DB::table('members')->where('id', $bannedOtherwise->getKey())->update(['is_login_rejected' => 2]);
        $this->assertTrue($bannedOtherwise->fresh()->is_login_rejected);
        $migration = $this->migration();
        $migration->down();
        foreach ([$banned, $bannedOtherwise, $active] as $member) {
            DB::table('email_change_requests')->insert([
                'member_id' => $member->getKey(), 'new_email' => 'pending'.$member->getKey().'@example.com',
                'token' => hash('sha256', 'token'.$member->getKey()), 'created_at' => now(),
            ]);
        }

        $migration->up();

        $this->assertSame([$active->getKey()], DB::table('email_change_requests')->pluck('member_id')->map(fn ($value): int => (int) $value)->all());
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_07_000001_add_member_session_generation_to_email_change_requests.php');
    }
}
