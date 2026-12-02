<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Starting a set-up used to mint codes nobody was shown, and they would now pass for the member's own (docs/internals/security.md, "Member two-factor authentication").
    public function up(): void
    {
        DB::table('members')
            ->whereNull('two_factor_confirmed_at')
            ->whereNotNull('two_factor_recovery_codes')
            ->update(['two_factor_recovery_codes' => null]);
    }

    // The cleared codes cannot be put back.
    public function down(): void {}
};
