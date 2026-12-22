<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The names are literals: a migration must keep meaning what it meant on the day it ran. Rows only, no
 * mail or push, so migrating a copy of a site reaches none of its members.
 */
return new class extends Migration
{
    private const KEY = 'ai_owner_shown_from';

    private const TYPE = 'ai_owner_shown';

    private const FULL_DAYS_AHEAD = 14;

    public function up(): void
    {
        DB::transaction(function (): void {
            $owners = DB::table('members')->whereNotNull('owner_member_id')->distinct()->orderBy('owner_member_id')->pluck('owner_member_id');

            if ($owners->isEmpty() || DB::table('sns_settings')->where('key', self::KEY)->exists()) {
                return;
            }

            $now = now();
            $from = now()->addDays(self::FULL_DAYS_AHEAD + 1)->startOfDay()->utc()->toIso8601ZuluString();
            DB::table('sns_settings')->insert(['key' => self::KEY, 'value' => $from]);

            // Eight columns a row; SQLite before 3.32 binds at most 999 values in one statement.
            foreach ($owners->chunk(100) as $chunk) {
                DB::table('notifications')->insert($chunk->map(fn (int|string $owner): array => [
                    'id' => (string) Str::uuid(),
                    'type' => self::TYPE,
                    'notifiable_type' => 'member',
                    'notifiable_id' => $owner,
                    'data' => json_encode(['kind' => self::TYPE, 'shown_from' => $from]),
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all());
            }
        });
    }

    public function down(): void
    {
        DB::table('notifications')->where('type', self::TYPE)->delete();
        DB::table('sns_settings')->where('key', self::KEY)->delete();
    }
};
