<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Auth\PasswordScheme;
use App\Models\Member;
use App\Models\UpgradeState;
use App\Upgrade\Runner\PasswordWrap;
use App\Upgrade\Runner\RunReport;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * The post-walk wrap pass: every bare-MD5 password becomes bcrypt(md5hex) + password_scheme,
 * everything else is left alone, and the bare-MD5 predicate makes re-runs and resumes no-ops over
 * already-wrapped rows. MySQL only (REGEXP predicate).
 */
class PasswordWrapTest extends UpgradeSqlTestCase
{
    /** @return list<string> */
    private function runWrap(array $tables = ['members']): array
    {
        $lines = [];
        $ok = (new PasswordWrap)->run($tables, new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        $this->assertTrue($ok);

        return $lines;
    }

    public function test_a_failed_wrap_records_the_pdo_message_only_and_reports_the_exception(): void
    {
        $this->seedBareMd5Member('secret');
        Exceptions::fake();
        // A trigger, not an ALTER: this lane shares its migrated app tables across tests.
        DB::unprepared("CREATE TRIGGER refuse_wrap BEFORE UPDATE ON `members` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'trigger refused'");

        try {
            $ok = (new PasswordWrap)->run(['members'], new RunReport(function (string $line) use (&$lines): void {
                $lines[] = $line;
            }));
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS refuse_wrap');
        }

        $this->assertFalse($ok);
        Exceptions::assertReported(QueryException::class);
        $error = (string) UpgradeState::query()->where('step_key', 'password_wrap_members')->value('error');
        $this->assertStringStartsWith('SQLSTATE[45000]', $error);
        // The bindings of the failed UPDATE are the bcrypt hashes; neither they nor the SQL may land in the checkpoint.
        $this->assertStringNotContainsString('$2y$', $error);
        $this->assertStringNotContainsString('update', $error);
        $this->assertStringStartsWith('FAIL password_wrap_members: SQLSTATE[45000]', end($lines));
    }

    private function seedBareMd5Member(string $plaintext): Member
    {
        $member = Member::factory()->create();
        DB::table('members')->where('id', $member->getKey())->update(['password' => md5($plaintext)]);

        return $member->fresh();
    }

    public function test_wraps_bare_md5_rows_and_leaves_everything_else_alone(): void
    {
        $legacy = $this->seedBareMd5Member('secret');
        $bcryptMember = Member::factory()->create(); // factory password is already bcrypt
        $bcryptBefore = $bcryptMember->fresh()->password;
        $nullMember = Member::factory()->create();
        DB::table('members')->where('id', $nullMember->getKey())->update(['password' => null]);

        $this->runWrap();

        $legacy = $legacy->fresh();
        // Wrapped: bcrypt over the md5 hex, at the import-time cost, flagged.
        $this->assertStringStartsWith('$2y$10$', $legacy->password);
        $this->assertTrue(Hash::check(md5('secret'), $legacy->password));
        $this->assertSame(PasswordScheme::Md5Bcrypt->value, $legacy->password_scheme);

        $this->assertSame($bcryptBefore, $bcryptMember->fresh()->password);
        $this->assertNull($bcryptMember->fresh()->password_scheme);
        $this->assertNull($nullMember->fresh()->password);
        $this->assertNull($nullMember->fresh()->password_scheme);

        $this->assertSame(1, UpgradeState::where('step_key', 'password_wrap_members')
            ->where('status', UpgradeState::STATUS_COMPLETED)->where('rows_affected', 1)->count());
        $this->assertFalse(UpgradeState::where('step_key', 'password_wrap_admin_users')->exists());
    }

    public function test_a_completed_pass_is_skipped_and_a_failed_one_resumes(): void
    {
        $wrapped = $this->seedBareMd5Member('first');
        $this->runWrap();
        $wrappedHash = $wrapped->fresh()->password;

        // Completed → SKIP, nothing rewritten (a rewrap would produce a different salt).
        $lines = $this->runWrap();
        $this->assertContains('SKIP password_wrap_members: already completed', $lines);
        $this->assertSame($wrappedHash, $wrapped->fresh()->password);

        // A failed pass resumes: only the still-bare row matches the predicate again.
        UpgradeState::where('step_key', 'password_wrap_members')->update(['status' => UpgradeState::STATUS_FAILED]);
        $remaining = $this->seedBareMd5Member('second');

        $this->runWrap(['members']);

        $this->assertSame($wrappedHash, $wrapped->fresh()->password);
        $this->assertTrue(Hash::check(md5('second'), $remaining->fresh()->password));
        $this->assertSame(1, (int) UpgradeState::where('step_key', 'password_wrap_members')->value('rows_affected'));
    }

    public function test_several_processes_give_each_member_the_hash_of_their_own_password(): void
    {
        $members = array_map(fn (int $n): Member => $this->seedBareMd5Member("secret{$n}"), range(1, 5));
        $lines = [];

        // Two processes of two rows: a full round, then one row left for a single process.
        $ok = (new PasswordWrap(processes: 2, chunk: 2))->run(['members'], new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        $this->assertTrue($ok, implode("\n", $lines));
        foreach ($members as $i => $member) {
            $member = $member->fresh();
            $this->assertStringStartsWith('$2y$10$', $member->password);
            $this->assertTrue(Hash::check(md5('secret'.($i + 1)), $member->password));
            $this->assertSame(PasswordScheme::Md5Bcrypt->value, $member->password_scheme);
        }
        $this->assertContains('WRAP password_wrap_members: 4 rows so far', $lines);
        $this->assertSame(5, (int) UpgradeState::where('step_key', 'password_wrap_members')->value('rows_affected'));
    }

    public function test_a_failed_process_leaves_the_passwords_and_says_how_to_go_on(): void
    {
        $member = $this->seedBareMd5Member('secret');
        Exceptions::fake();
        Concurrency::shouldReceive('driver->run')->andThrow(new Exception('Concurrent process failed with exit code [255]. Message: '));
        $lines = [];

        $ok = (new PasswordWrap(processes: 2))->run(['members'], new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        $this->assertFalse($ok);
        $this->assertStringContainsString('running again without --processes', end($lines));
        $this->assertSame(md5('secret'), $member->fresh()->password);
    }

    public function test_only_tables_owned_by_the_run_are_wrapped(): void
    {
        $legacy = $this->seedBareMd5Member('secret');

        $this->runWrap(['friendships']);

        $this->assertSame(md5('secret'), $legacy->fresh()->password);
        $this->assertSame(0, UpgradeState::count());
    }

    public function test_plan_writes_nothing(): void
    {
        $legacy = $this->seedBareMd5Member('secret');
        $lines = [];

        (new PasswordWrap)->plan(new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        $this->assertStringContainsString('PLAN', implode("\n", $lines));
        $this->assertSame(md5('secret'), $legacy->fresh()->password);
        $this->assertSame(0, UpgradeState::count());
    }
}
