<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeleteLoginCodeMailTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_02_000003_delete_login_code_mail_templates.php');
    }

    private function savedTemplate(string $key): int
    {
        $id = DB::table('mail_templates')->insertGetId(['key' => $key, 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mail_template_translations')->insert([
            ['mail_template_id' => $id, 'locale' => 'ja', 'subject' => 's', 'body' => 'b', 'created_at' => now(), 'updated_at' => now()],
            ['mail_template_id' => $id, 'locale' => 'en', 'subject' => 's', 'body' => 'b', 'created_at' => now(), 'updated_at' => now()],
        ]);

        return $id;
    }

    public function test_only_the_saved_sign_in_code_template_goes(): void
    {
        $gone = $this->savedTemplate('login-code');
        $kept = $this->savedTemplate('password-reset');

        $this->migration()->up();

        $this->assertFalse(DB::table('mail_templates')->where('id', $gone)->exists());
        $this->assertSame(0, DB::table('mail_template_translations')->where('mail_template_id', $gone)->count());
        $this->assertTrue(DB::table('mail_templates')->where('id', $kept)->exists());
        $this->assertSame(2, DB::table('mail_template_translations')->where('mail_template_id', $kept)->count());
    }
}
