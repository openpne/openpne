<?php

namespace Tests\Feature\Migrations;

use App\Models\Member;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Tests\TestCase;

class ClearRecoveryCodesOfUnconfirmedTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_02_000001_clear_recovery_codes_of_unconfirmed_two_factor.php');
    }

    public function test_codes_minted_by_a_set_up_never_confirmed_are_cleared(): void
    {
        // What a set-up started before this release left behind: codes the member has never seen.
        $pending = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($pending, force: true);
        $pending->passkeys()->create(['name' => 'phone', 'credential_id' => 'pending-key', 'credential' => []]);
        $this->assertCount(8, $pending->fresh()->recoveryCodes());

        $this->migration()->up();

        $this->assertNull($pending->fresh()->two_factor_recovery_codes);
        $this->assertNotNull($pending->fresh()->two_factor_secret);
    }

    public function test_codes_of_a_confirmed_factor_are_kept(): void
    {
        $confirmed = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($confirmed, force: true);
        $confirmed->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();
        $codes = $confirmed->fresh()->recoveryCodes();

        $this->migration()->up();

        $this->assertSame($codes, $confirmed->fresh()->recoveryCodes());
    }
}
