<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A non-null owner is the single positive test for an AI account; nothing infers one from a missing
 * email.
 */
return new class extends Migration
{
    private const CHECK = 'chk_members_ai_account_has_no_credentials';

    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            // RESTRICT, not CASCADE: removing a member has to run WithdrawMember (group seats, file
            // bytes, tokens, feed rows), which a DB cascade would skip.
            $table->foreignId('owner_member_id')->nullable()->constrained('members')->restrictOnDelete();

            // InnoDB backs every foreign key with an index and SQLite backs none, so the index is
            // added on the SQLite lane only.
            if ($this->onSqlite()) {
                $table->index('owner_member_id');
            }
        });

        $this->addCredentialConstraint();
    }

    public function down(): void
    {
        $this->dropCredentialConstraint();

        Schema::table('members', function (Blueprint $table) {
            if ($this->onSqlite()) {
                $table->dropIndex(['owner_member_id']);
            }

            $table->dropConstrainedForeignId('owner_member_id');
        });
    }

    /**
     * "An owned row holds no credential", as the engine states it: a CHECK on MySQL, and on SQLite —
     * which cannot add one to an existing table — the pair of BEFORE triggers that says the same
     * thing (the shape member_blocks uses for its pairwise-distinct rule).
     */
    private function addCredentialConstraint(): void
    {
        $message = 'a member with an owner (an AI account) must have no email, no password and no remember token';

        if ($this->onSqlite()) {
            DB::unprepared(sprintf(
                'CREATE TRIGGER %1$s_insert BEFORE INSERT ON members
                 FOR EACH ROW WHEN NEW.owner_member_id IS NOT NULL AND (NEW.email IS NOT NULL OR NEW.password IS NOT NULL OR NEW.remember_token IS NOT NULL)
                 BEGIN SELECT RAISE(ABORT, \'%2$s\'); END;
                 CREATE TRIGGER %1$s_update BEFORE UPDATE ON members
                 FOR EACH ROW WHEN NEW.owner_member_id IS NOT NULL AND (NEW.email IS NOT NULL OR NEW.password IS NOT NULL OR NEW.remember_token IS NOT NULL)
                 BEGIN SELECT RAISE(ABORT, \'%2$s\'); END;',
                self::CHECK, $message
            ));

            return;
        }

        DB::statement(sprintf(
            'ALTER TABLE `members` ADD CONSTRAINT `%s` CHECK (`owner_member_id` IS NULL OR (`email` IS NULL AND `password` IS NULL AND `remember_token` IS NULL))',
            self::CHECK
        ));
    }

    private function dropCredentialConstraint(): void
    {
        if ($this->onSqlite()) {
            // Ahead of the column drop, which rebuilds the table on SQLite and would take the
            // triggers with it — dropping them by name keeps down() saying what it does.
            DB::unprepared(sprintf(
                'DROP TRIGGER IF EXISTS %1$s_insert; DROP TRIGGER IF EXISTS %1$s_update;',
                self::CHECK
            ));

            return;
        }

        // MySQL takes DROP CONSTRAINT from 8.0.19 only, and MariaDB takes no DROP CHECK.
        $keyword = DB::getDriverName() === 'mariadb' ? 'CONSTRAINT' : 'CHECK';
        DB::statement(sprintf('ALTER TABLE `members` DROP %s `%s`', $keyword, self::CHECK));
    }

    private function onSqlite(): bool
    {
        return Schema::getConnection()->getDriverName() === 'sqlite';
    }
};
