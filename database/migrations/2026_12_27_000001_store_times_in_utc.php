<?php

declare(strict_types=1);

use App\Database\InstantColumns;
use App\Database\StoredTimeConversion;
use App\Database\TimesToUtc;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Until this migration the database held times on the site's clock (docs/internals/runtime.md, "Site
 * timezone"). It can be cut off and run again: see StoredTimeConversion. The tables are named rather than
 * discovered, since an upgraded site keeps OpenPNE 3's and its own in the same database.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::pretending()) {
            return;
        }

        new TimesToUtc(DB::connection(), InstantColumns::TABLES)->convert();
    }

    public function down(): void
    {
        if (DB::pretending()) {
            return;
        }

        new TimesToUtc(DB::connection(), InstantColumns::TABLES)->takeBack();
        Schema::dropIfExists(StoredTimeConversion::PROGRESS);
    }
};
