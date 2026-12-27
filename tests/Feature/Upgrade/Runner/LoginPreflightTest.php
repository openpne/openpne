<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Rules\MailableEmailAddress;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\LoginPreflight;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Runner\Warning;
use App\Upgrade\SourceSchema;
use App\Upgrade\Steps\MemberUpgrade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class LoginPreflightTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['member', 'member_config', 'admin_user'];
    }

    public function test_it_counts_the_logins_that_would_carry_whitespace_at_either_end(): void
    {
        $this->seedMember(1, ['pc_address' => 'plain@example.com']);
        $this->seedMember(2, ['pc_address' => 'trailing@example.com ']);
        $this->seedMember(3, ['pc_address' => '', 'mobile_address' => "\u{3000}mobile@example.com"]);
        // The latest pc_address is what migrates, so the earlier padded one is not counted.
        $this->seedMember(4, ['pc_address' => ' old@example.com']);
        $this->seedMember(4, ['pc_address' => 'new@example.com']);
        $this->seedMember(5, ['pc_address' => 'inactive@example.com '], isActive: 0);

        $report = (new LoginPreflight)->inspect([new MemberUpgrade], '', null);

        $this->assertSame([], $report->errors);
        $this->assertEquals([
            new Warning(LoginPreflight::W_MEMBER_EMAIL, LoginPreflight::message(LoginPreflight::W_MEMBER_EMAIL, 2, [2, 3]), 2),
        ], $report->warnings);
    }

    public function test_it_counts_the_member_emails_with_a_character_outside_printable_ascii(): void
    {
        $this->seedMember(1, ['pc_address' => 'たろう@example.com']);
        $this->seedMember(2, ['pc_address' => 'ｕｓｅｒ@example.com']);
        $this->seedMember(3, ['pc_address' => "a\x01b@example.com"]);
        $this->seedMember(4, ['pc_address' => 'a b@example.com']);
        $this->seedMember(5, ['pc_address' => 'taro,yamada@example.com']);
        $this->seedMember(6, ['pc_address' => 'padded@example.com ']);
        $this->seedMember(7, ['pc_address' => ' じろう@example.com']);

        $report = (new LoginPreflight)->inspect([new MemberUpgrade], '', null);

        $this->assertEquals([
            new Warning(LoginPreflight::W_MEMBER_EMAIL, LoginPreflight::message(LoginPreflight::W_MEMBER_EMAIL, 2, [6, 7]), 2),
            new Warning(LoginPreflight::W_MEMBER_EMAIL_NON_ASCII, LoginPreflight::message(LoginPreflight::W_MEMBER_EMAIL_NON_ASCII, 5, [1, 2, 3, 4, 7]), 5),
            new Warning(LoginPreflight::W_MEMBER_EMAIL_UNDELIVERABLE, LoginPreflight::message(LoginPreflight::W_MEMBER_EMAIL_UNDELIVERABLE, 1, [5]), 1),
        ], $report->warnings);
    }

    public function test_it_counts_the_member_emails_no_mail_can_be_sent_to(): void
    {
        $refused = ['taro', 'taro,yamada@example.com', 'taro@@example.com', 'taro..yamada@example..com'];
        foreach ([...$refused, 'taro.yamada-_@example.com', '"taro..yamada"@example.com', 'taro..yamada@example.com', 'taro.@example.com', '.taro@example.com'] as $index => $address) {
            $this->seedMember($index + 1, ['mobile_address' => $address]);
        }

        $this->assertEquals([
            new Warning(LoginPreflight::W_MEMBER_EMAIL_UNDELIVERABLE, LoginPreflight::message(LoginPreflight::W_MEMBER_EMAIL_UNDELIVERABLE, 4, [1, 2, 3, 4]), 4),
        ], (new LoginPreflight)->inspect([new MemberUpgrade], '', null)->warnings);
        foreach ($refused as $address) {
            $this->assertTrue(Validator::make(['email' => $address], ['email' => new MailableEmailAddress])->fails(), $address);
            try {
                Mail::raw('body', fn ($message) => $message->to($address)->subject('raw'));
                $this->fail("The mailer takes {$address}.");
            } catch (RfcComplianceException) {
            }
        }
    }

    public function test_a_run_warns_and_migrates_the_value_as_it_is(): void
    {
        $this->seedMember(2, ['pc_address' => 'trailing@example.com ', 'password' => md5('x')]);
        $lines = [];

        $ok = (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->run(
            new RunOptions,
            function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        $this->assertTrue($ok, implode("\n", $lines));
        $this->assertContains('WARN '.LoginPreflight::W_MEMBER_EMAIL.': '.LoginPreflight::message(LoginPreflight::W_MEMBER_EMAIL, 1, [2]), $lines);
        $this->assertSame('trailing@example.com ', DB::table('members')->where('id', 2)->value('email'));
    }

    public function test_two_members_who_would_carry_one_address_stop_the_run_before_any_write(): void
    {
        $this->seedMember(1, ['pc_address' => 'Taro@example.com']);
        $this->seedMember(2, ['pc_address' => 'taro@example.com']);
        $this->seedMember(3, ['pc_address' => 'hanako@example.com']);
        $this->seedMember(4, ['mobile_address' => 'hanako@example.com']);
        // Neither takes the address: one signs in with another, one never finished registering.
        $this->seedMember(5, ['pc_address' => 'jiro@example.com', 'mobile_address' => 'taro@example.com']);
        $this->seedMember(6, ['pc_address' => 'jiro@example.com'], isActive: 0);
        // An accent makes another address, and members with none share nothing.
        $this->seedMember(7, ['pc_address' => 'tarò@example.com']);
        $this->seedMember(8, []);
        $this->seedMember(9, []);
        $lines = [];

        $ok = (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->run(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertFalse($ok);
        $this->assertContains('ERROR '.LoginPreflight::sharedAddressMessage(2, ['1, 2', '3, 4']), $lines);
        $this->assertDatabaseCount('members', 0);
    }

    public function test_it_is_silent_without_padded_logins(): void
    {
        $this->seedMember(1, ['pc_address' => 'plain@example.com']);
        $this->seedMember(2, ['mobile_address' => 'mobile@example.com']);

        $this->assertSame([], (new LoginPreflight)->inspect([new MemberUpgrade], '', null)->warnings);
    }

    public function test_it_counts_the_members_that_would_migrate_with_no_address(): void
    {
        $this->seedMember(1, ['pc_address' => 'plain@example.com']);
        $this->seedMember(2, []);
        $this->seedMember(3, ['pc_address' => '', 'mobile_address' => '']);
        $this->seedMember(4, ['openid' => 'https://id.example.com/taro']);
        $this->seedMember(5, [], isActive: 0);
        // The latest row is what migrates, so a blank one over an older address counts.
        $this->seedMember(6, ['pc_address' => 'old@example.com']);
        $this->seedMember(6, ['pc_address' => '']);
        $this->seedMember(7, ['pc_address' => '', 'mobile_address' => 'mobile@example.com']);
        foreach ([8, 9, 10] as $id) {
            $this->seedMember($id, []);
        }

        $this->assertEquals([
            new Warning(LoginPreflight::W_MEMBER_NO_EMAIL, LoginPreflight::message(LoginPreflight::W_MEMBER_NO_EMAIL, 7, [2, 3, 4, 6, 8]), 7),
        ], (new LoginPreflight)->inspect([new MemberUpgrade], '', null)->warnings);
    }

    public function test_it_counts_the_members_whose_mobile_address_is_left_behind(): void
    {
        $this->seedMember(1, ['pc_address' => 'pc@example.com', 'mobile_address' => 'mobile@example.com']);
        $this->seedMember(2, ['pc_address' => 'same@example.com', 'mobile_address' => 'Same@example.com ']);
        $this->seedMember(3, ['pc_address' => '', 'mobile_address' => 'only@example.com']);
        $this->seedMember(4, ['pc_address' => 'pc4@example.com', 'mobile_address' => '']);
        $this->seedMember(5, ['pc_address' => 'pc5@example.com', 'mobile_address' => 'm5@example.com'], isActive: 0);
        // The latest row is what OpenPNE 3 read.
        $this->seedMember(6, ['pc_address' => 'pc6@example.com', 'mobile_address' => 'm6@example.com']);
        $this->seedMember(6, ['mobile_address' => 'pc6@example.com']);

        $this->assertEquals([
            new Warning(LoginPreflight::W_MEMBER_MOBILE_ADDRESS, LoginPreflight::message(LoginPreflight::W_MEMBER_MOBILE_ADDRESS, 1, [1]), 1),
        ], (new LoginPreflight)->inspect([new MemberUpgrade], '', null)->warnings);
    }

    public function test_a_run_warns_of_a_member_with_no_address_and_migrates_them_without_one(): void
    {
        $this->seedMember(1, ['pc_address' => 'plain@example.com', 'password' => md5('x')]);
        $this->seedMember(2, ['password' => md5('x')]);
        $warning = 'WARN '.LoginPreflight::W_MEMBER_NO_EMAIL.': '.LoginPreflight::message(LoginPreflight::W_MEMBER_NO_EMAIL, 1, [2]);
        $planned = [];
        (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->run(
            new RunOptions(dryRun: true),
            function (string $line) use (&$planned): void {
                $planned[] = $line;
            },
        );
        $this->assertContains($warning, $planned);
        $lines = [];

        $ok = (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->run(
            new RunOptions,
            function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        $this->assertTrue($ok, implode("\n", $lines));
        $this->assertContains($warning, $lines);
        $this->assertTrue(DB::table('members')->where('id', 2)->exists());
        $this->assertNull(DB::table('members')->where('id', 2)->value('email'));
    }

    public function test_the_source_administrators_are_counted_and_none_is_copied(): void
    {
        $this->seedMember(1, ['pc_address' => 'plain@example.com', 'password' => md5('x')]);
        $this->seedAdmin(7, 'root');
        $this->seedAdmin(8, 'staff');
        $lines = [];

        $this->assertEquals(
            [new Warning(LoginPreflight::W_ADMIN_USER_NOT_COPIED, LoginPreflight::message(LoginPreflight::W_ADMIN_USER_NOT_COPIED, 2, []), 2)],
            (new LoginPreflight)->inspect([new MemberUpgrade], '', null)->warnings,
        );
        $ok = (new UpgradeRunner(new InsertSelectCompiler, [new MemberUpgrade]))->run(
            new RunOptions,
            function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        $this->assertTrue($ok, implode("\n", $lines));
        $this->assertContains('WARN '.LoginPreflight::W_ADMIN_USER_NOT_COPIED.': '.LoginPreflight::message(LoginPreflight::W_ADMIN_USER_NOT_COPIED, 2, []), $lines);
        $this->assertSame(0, DB::table('members')->whereNotNull('admin_granted_at')->count());
    }

    public function test_a_source_without_admin_user_is_silent_about_it(): void
    {
        DB::statement('drop table admin_user');

        $this->assertSame([], (new LoginPreflight)->inspect([new MemberUpgrade], '', null)->warnings);
    }

    public function test_the_source_administrators_are_counted_under_the_source_prefix(): void
    {
        DB::statement('drop table admin_user');
        DB::statement(str_replace('`admin_user`', '`op_admin_user`', SourceSchema::default()->createStatement('admin_user', withoutForeignKeys: true)));

        try {
            DB::table('op_admin_user')->insert(['id' => 1, 'username' => 'root', 'password' => md5('secret'),
                'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);

            $this->assertEquals(
                [new Warning(LoginPreflight::W_ADMIN_USER_NOT_COPIED, LoginPreflight::message(LoginPreflight::W_ADMIN_USER_NOT_COPIED, 1, []), 1)],
                (new LoginPreflight)->inspect([], 'op_', null)->warnings,
            );
        } finally {
            DB::statement('drop table if exists op_admin_user');
        }
    }

    /** @param  array<string, string>  $config */
    private function seedMember(int $id, array $config, int $isActive = 1): void
    {
        DB::table('member')->insertOrIgnore([
            'id' => $id, 'name' => "Member {$id}", 'is_login_rejected' => 0, 'is_active' => $isActive,
            'created_at' => '2018-03-04 12:34:56', 'updated_at' => '2019-06-07 01:02:03',
        ]);
        foreach ($config as $name => $value) {
            DB::table('member_config')->insert([
                'member_id' => $id, 'name' => $name, 'value' => $value, 'name_value_hash' => md5($name.$value),
                'created_at' => '2018-03-04 12:34:56', 'updated_at' => '2019-06-07 01:02:03',
            ]);
        }
    }

    private function seedAdmin(int $id, string $username): void
    {
        DB::table('admin_user')->insert([
            'id' => $id, 'username' => $username, 'password' => md5('secret'),
            'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05',
        ]);
    }
}
