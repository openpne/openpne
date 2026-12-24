<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The set every site offered until it could choose its own, in its order. */
    private const EMOJI = [
        "\u{1F44D}", "\u{2764}\u{FE0F}", "\u{1F602}", "\u{1F62E}", "\u{1F622}", "\u{1F64F}", "\u{1F389}", "\u{2705}",
    ];

    public function up(): void
    {
        Schema::create('site_reactions', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 10);
            // An emoji itself, or the name of a word or a picture.
            $table->string('name', 32);
            $table->string('color', 10)->nullable();
            // files.id is a signed INT.
            $table->integer('file_id')->nullable()->index();
            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
            $table->string('effect', 10)->default('none');
            $table->boolean('is_enabled')->default(true);
            $table->integer('sort_order')->nullable();
            $table->datetimes();
        });

        $now = now();
        foreach (self::EMOJI as $index => $emoji) {
            DB::table('site_reactions')->insert([
                'kind' => 'emoji',
                'name' => $emoji,
                'effect' => $emoji === "\u{1F389}" ? 'confetti' : 'none',
                'sort_order' => ($index + 1) * 10,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_reactions');
    }
};
