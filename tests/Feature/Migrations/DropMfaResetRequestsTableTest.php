<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Models\Member;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DropMfaResetRequestsTableTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_02_000002_drop_mfa_reset_requests_table.php');
    }

    public function test_the_table_and_a_saved_copy_of_the_links_mail_go_and_other_saved_mails_stay(): void
    {
        $this->migration()->down();
        DB::table('mfa_reset_requests')->insert(['member_id' => Member::factory()->create()->getKey(), 'token' => 'pending', 'created_at' => now()]);
        foreach (['mfa-reset-link', 'mfa-disabled'] as $key) {
            $id = DB::table('mail_templates')->insertGetId(['key' => $key, 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('mail_template_translations')->insert(['mail_template_id' => $id, 'locale' => 'ja', 'subject' => 's', 'body' => 'b']);
        }

        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('mfa_reset_requests'));
        $this->assertSame(['mfa-disabled'], DB::table('mail_templates')->pluck('key')->all());
        $this->assertSame(1, DB::table('mail_template_translations')->count());
    }
}
