<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('friendships', function (Blueprint $table) {
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignId('friend_id')->constrained('members')->cascadeOnDelete();
            $table->dateTime('created_at');

            $table->primary(['member_id', 'friend_id']);
            // SQLite does not auto-index FK columns; MySQL/InnoDB does.
            $table->index('friend_id');
        });

        $this->addPairwiseDistinctConstraint('friendships', 'member_id', 'friend_id');
    }

    public function down(): void
    {
        $this->dropPairwiseDistinctConstraint('friendships');
        Schema::dropIfExists('friendships');
    }

    protected function addPairwiseDistinctConstraint(string $table, string $a, string $b): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared(sprintf(
                'CREATE TRIGGER %1$s_distinct_insert BEFORE INSERT ON %1$s
                 FOR EACH ROW WHEN NEW.%2$s = NEW.%3$s
                 BEGIN SELECT RAISE(ABORT, \'%1$s.%2$s must differ from %1$s.%3$s\'); END;
                 CREATE TRIGGER %1$s_distinct_update BEFORE UPDATE ON %1$s
                 FOR EACH ROW WHEN NEW.%2$s = NEW.%3$s
                 BEGIN SELECT RAISE(ABORT, \'%1$s.%2$s must differ from %1$s.%3$s\'); END;',
                $table, $a, $b
            ));
        } else {
            DB::statement(sprintf(
                'ALTER TABLE `%1$s` ADD CONSTRAINT `chk_%1$s_distinct` CHECK (`%2$s` <> `%3$s`)',
                $table, $a, $b
            ));
        }
    }

    protected function dropPairwiseDistinctConstraint(string $table): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared(sprintf(
                'DROP TRIGGER IF EXISTS %1$s_distinct_insert;
                 DROP TRIGGER IF EXISTS %1$s_distinct_update;',
                $table
            ));
        } else {
            // MySQL takes DROP CONSTRAINT from 8.0.19 only, and MariaDB takes no DROP CHECK.
            DB::statement(sprintf(
                'ALTER TABLE `%1$s` DROP %2$s `chk_%1$s_distinct`',
                $table, $driver === 'mariadb' ? 'CONSTRAINT' : 'CHECK'
            ));
        }
    }
};
