<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_operations', function (Blueprint $table) {
            $table->id();
            // Neither member id is a foreign key: the record outlives the member it names.
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->string('operation', 64);
            $table->unsignedBigInteger('member_id')->nullable();
            $table->string('subject', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('details')->nullable();
            $table->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_operations');
    }
};
