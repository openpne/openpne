<?php

declare(strict_types=1);

namespace Tests\Feature\SiteReport;

use App\Models\Member;
use App\SiteCheck\Finding;
use App\SiteCheck\SiteLayout;
use App\SiteReport\LoggedErrors;
use App\SiteReport\Shown;
use App\SiteReport\SiteReport;
use App\Support\SnsSettingKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** docs/internals/runtime.md, "Report for an AI". */
class SiteReportTest extends TestCase
{
    use RefreshDatabase;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->log = sys_get_temp_dir().'/openpne-report-test-'.bin2hex(random_bytes(4)).'.log';
        config(['logging.default' => 'single', 'logging.channels.single.path' => $this->log, 'logging.channels.single.level' => 'debug']);
        Log::forgetChannel('single');
    }

    protected function tearDown(): void
    {
        File::delete($this->log);
        parent::tearDown();
    }

    private function report(): string
    {
        $this->assertSame(0, Artisan::call('openpne:report', ['--without-web' => true, '--lang' => 'en']));

        return Artisan::output();
    }

    /** @param  list<Finding>  $findings */
    private function render(array $findings): string
    {
        return app(SiteReport::class, ['layout' => new SiteLayout('/home/taro/site', '/home/taro/site/public', '/home/taro/site/storage', '/home/taro/site/bootstrap/cache', '/home/taro/site/.env')])->render($findings, 'en');
    }

    public function test_it_names_an_error_and_where_it_is_and_nothing_of_what_was_written(): void
    {
        Member::factory()->create(['name' => 'Hanako Secret', 'email' => 'hanako@example.com']);
        foreach ([1, 2] as $ignored) {
            try {
                DB::select('select * from no_such_table where body = ?', ['My private diary']);
            } catch (QueryException $e) {
                report($e);
            }
        }
        Log::warning('Not an error, by hanako@example.com');
        $this->assertStringContainsString('My private diary', File::get($this->log));

        $report = $this->report();

        $this->assertMatchesRegularExpression('/^- Illuminate\\\\Database\\\\QueryException SQLSTATE\[\w+\] \d+ \(times: 2, latest: [\d :-]+\)$/m', $report);
        $this->assertStringContainsString('    tests/Feature/SiteReport/SiteReportTest.php:', $report);
        foreach (['private diary', 'no_such_table', 'Hanako', 'hanako', '@', base_path(), (string) config('app.key')] as $kept) {
            $this->assertStringNotContainsString($kept, $report);
        }
    }

    public function test_a_text_that_imitates_the_log_brings_nothing_in(): void
    {
        $now = now()->format('Y-m-d H:i:sP');
        File::put($this->log, implode("\n", [
            "[{$now}] production.ERROR: x {\"exception\":\"[object] (Hanako\\\\Tel09012345678Error(code: 0): x at /srv/Hanako.php:12)",
            '[stacktrace]', '#0 '.base_path('app/Hanako.php').'(3): x', '#1 '.base_path('storage/logs/Hanako.php').'(3): x',
            // Loading either would stop the command: one declares functions a second time, the other a class.
            "[{$now}] production.ERROR: x {\"exception\":\"[object] (App\\\\helpers(code: 0): x at ".base_path('app/helpers.php').':1)',
            "[{$now}] production.ERROR: x {\"exception\":\"[object] (Illuminate\\\\\\\\Database\\\\QueryException(code: 0): x at ".base_path('app/helpers.php').':1)',
            // One with a real name still shows no place that is not the code's, and no word of its message.
            "[{$now}] production.ERROR: Hanako {\"exception\":\"[object] (RuntimeException(code: Hanako): SQLSTATE of Hanako at /home/hanako/x.php:12)",
            '[stacktrace]', '#0 /home/hanako/x.php(3): Hanako()', '',
        ]));

        $report = $this->report();

        $this->assertStringNotContainsStringIgnoringCase('hanako', $report);
        $this->assertStringNotContainsString('helpers', $report);
        $this->assertStringContainsString('- RuntimeException (times: 1', $report);
    }

    public function test_old_errors_and_a_log_kept_elsewhere(): void
    {
        File::put($this->log, '['.now()->subDays(LoggedErrors::DAYS + 1)->format('Y-m-d H:i:sP').'] production.ERROR: x {"exception":"[object] (RuntimeException(code: 0): x at /x.php:1)'."\n");
        $this->assertStringNotContainsString('RuntimeException', $this->report());

        config(['logging.default' => 'syslog']);
        $this->assertStringContainsString('The log is not kept in a file this can read.', $this->report());
    }

    public function test_a_setting_shows_a_choice_and_only_that_there_is_a_text(): void
    {
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'open');
        $this->setSnsSetting(SnsSettingKey::FeatureDiaryEnabled, false);
        $this->setSnsSetting(SnsSettingKey::AdminMailAddress, 'boss@example.org');
        $this->setSnsSetting(SnsSettingKey::PrivacyPolicy, 'Ask Hanako.');
        $this->setSnsSetting(SnsSettingKey::SnsName, 'Hanako fan club');

        $report = $this->report();

        foreach (['registration_mode = open', 'feature_diary_enabled = off', 'admin_mail_address = (a text is set)', 'privacy_policy = (a text is set)', 'sns_name = (a text is set)'] as $line) {
            $this->assertStringContainsString("\n{$line}\n", $report);
        }
        $this->assertStringNotContainsString('boss', $report);
        $this->assertStringNotContainsString('Hanako', $report);
    }

    public function test_the_lines_of_the_check_leave_out_addresses_names_and_the_words_of_a_server(): void
    {
        $report = $this->render([
            Finding::fail('db.connect', 'db_connect_failed', ['reason' => "SQLSTATE[HY000] [1045] Access denied for user 'taro_db'@'10.1.2.3' (using password: YES)"]),
            Finding::fail('web.root', 'web_unreachable', ['url' => 'https://sns.taro.example', 'reason' => 'cURL error 6: Could not resolve host: sns.taro.example']),
            Finding::fail('web.root', 'web_redirect', ['url' => 'https://sns.taro.example', 'location' => 'https://taro.example/?token=1']),
            Finding::fail('env.mode', 'env_mode_open', ['mode' => '644', 'path' => '/home/taro/site/.env']),
            Finding::fail('data.mode', 'data_mode_open', ['mode' => '755', 'path' => '/home/taro/openpne-data']),
            Finding::ok('cli.php', 'cli_php', ['version' => '8.5.1', 'path' => '/home/taro/bin/php8.5']),
            Finding::ok('db.backup_tool', 'db_backup_tool', ['path' => '/usr/bin/mysqldump']),
            Finding::ok('db.backup_tool', 'db_backup_tool', ['path' => '/home2/jiro/bin/mariadb-dump']),
            Finding::fail('cli.writable', 'cli_writable_refused', ['list' => 'storage/logs, /home/taro, /home/jiro']),
            Finding::fail('data.mysql_options', 'data_mysql_options_refused', ['reason' => 'mysqldump: Got error: 1045: Access denied for user taro_db']),
            Finding::ok('tree', 'tree_htaccess_missing', ['path' => '/home/taro/site']),
        ]);

        foreach (['SQLSTATE[HY000] 1045', '<address> cannot be reached: cURL error 6.', 'chmod 600 <site>/.env', 'chmod 700 <beside the site>/openpne-data', '8.5.1 (<beside the site>/bin/php8.5)', 'with …/mariadb-dump.', '/usr/bin/mysqldump', 'storage/logs, <beside the site>, <left out>', 'error 1045', '<site>/.htaccess is missing'] as $shown) {
            $this->assertStringContainsString($shown, $report);
        }
        foreach (['taro', 'jiro', '10.1.2.3', 'token'] as $kept) {
            $this->assertStringNotContainsString($kept, $report);
        }
    }

    /** A line added to the check says what its values are before the report shows them. */
    public function test_every_placeholder_of_the_check_is_decided(): void
    {
        $lines = array_diff_key((require lang_path('en/console.php'))['check'], array_flip(['release', 'heading_web', 'not_installed', 'summary']));
        preg_match_all('/(?<![\w:]):([a-z_]+)/', implode("\n", $lines), $used);

        $this->assertSame([], array_values(array_diff(array_unique($used[1]), array_keys(Shown::PLACEHOLDERS))));
        $this->assertSame(array_keys((require lang_path('en/console.php'))['report']), array_keys((require lang_path('ja/console.php'))['report']));
    }

    /** A host or a password can stand on the wrong line of .env. */
    #[TestWith(['production', 'production'])]
    #[TestWith(['mysql', 'mysql'])]
    #[TestWith(['Asia/Tokyo', 'Asia/Tokyo'])]
    #[TestWith(['128M', '128M'])]
    #[TestWith(['hunter2pass', Shown::LEFT_OUT])]
    #[TestWith(['sns.taro.example', Shown::LEFT_OUT])]
    public function test_a_word_of_the_settings_is_one_the_software_knows(string $value, string $shown): void
    {
        $this->assertSame($shown, Shown::word($value));
    }

    #[TestWith(['/usr/home/taro/bin/php8.5', '…/php8.5'])]
    #[TestWith(['/opt/taro/bin/mysqldump', '…/mysqldump'])]
    #[TestWith(['/usr/local/php/8.5/bin/php', '/usr/local/php/8.5/bin/php'])]
    #[TestWith(['/opt/cpanel/ea-php85/root/usr/bin/php', '/opt/cpanel/ea-php85/root/usr/bin/php'])]
    public function test_a_program_is_shown_where_its_directory_names_no_account(string $path, string $shown): void
    {
        $this->assertSame($shown, (new Shown(SiteLayout::of($this->app)))->path($path));
    }

    /** @param  list<string>  $shown */
    #[TestWith(['MAIL_PASSWORD=hunter2 pass word', [], ['sets MAIL_PASSWORD cannot be read']])]
    #[TestWith(["DB_PASSWORD=\"hunter2\nAPP_NAME=x", [], ['sets DB_PASSWORD cannot be read']])]
    #[TestWith(['hunter2 = pass word', [], ['a line of .env cannot be read']])]
    #[TestWith(['', ['CACHE_STORE' => 'hunter2'], ['- InvalidArgumentException', 'app/Providers/']])]
    #[TestWith(['', ['APP_TIMEZONE' => 'hunter2'], ['- InvalidArgumentException', 'app/Support/SiteTimezone.php']])]
    public function test_a_site_that_does_not_start_is_reported_without_the_value_that_is_wrong(string $line, array $environment, array $shown): void
    {
        $directory = sys_get_temp_dir().'/openpne-report-test-'.bin2hex(random_bytes(4));
        File::makeDirectory($directory);
        File::put($directory.'/.env', 'APP_KEY=base64:'.base64_encode(random_bytes(32))."\n{$line}\n");
        try {
            $ran = Process::path(base_path())->env(['OPENPNE_ENV_PATH' => $directory, 'APP_CONFIG_CACHE' => $directory.'/config.php', ...$environment])
                ->run([PHP_BINARY, 'artisan', 'openpne:report', '--lang=en', '--without-web']);
        } finally {
            File::deleteDirectory($directory);
        }

        $this->assertSame(1, $ran->exitCode());
        foreach (['The site does not start', 'PHP: '.PHP_VERSION, ...$shown] as $expected) {
            $this->assertStringContainsString($expected, $ran->output());
        }
        foreach (['hunter2', base_path()] as $kept) {
            $this->assertStringNotContainsString($kept, $ran->output().$ran->errorOutput());
        }
    }

    public function test_a_log_it_cannot_read_is_not_a_log_without_errors(): void
    {
        config(['logging.channels.single.path' => '/nonexistent/laravel.log']);

        $this->assertStringContainsString('The log is not kept in a file this can read.', $this->report());
    }

    #[TestWith(['production', 'production'])]
    #[TestWith(['10.0.0.1', Shown::LEFT_OUT])]
    #[TestWith(['a@example.com', Shown::LEFT_OUT])]
    #[TestWith(['https://example.com', Shown::LEFT_OUT])]
    #[TestWith(["two\nlines", Shown::LEFT_OUT])]
    public function test_a_plain_value_is_a_word_or_a_figure(string $value, string $shown): void
    {
        $this->assertSame($shown, Shown::plain($value));
    }

    public function test_it_is_printed_where_the_database_does_not_answer(): void
    {
        config(['database.connections.gone' => ['driver' => 'sqlite', 'database' => '/nonexistent/hanako.sqlite'], 'database.default' => 'gone']);

        try {
            $report = $this->report();
        } finally {
            config(['database.default' => env('DB_CONNECTION', 'sqlite')]);
        }

        $this->assertStringContainsString("from the standard\ncould not be read\n", $report);
        $this->assertStringContainsString('The database does not answer: <left out>', $report);
        $this->assertStringNotContainsString('hanako', $report);
    }

    public function test_an_administrator_copies_it_from_the_panel(): void
    {
        $this->withoutVite();
        $this->actingAsAdmin();

        $this->get('/admin/site-report')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('site-report', false)
            ->where('report', fn (string $report): bool => str_contains($report, 'PHP: '.PHP_VERSION) && ! str_contains($report, (string) config('app.url'))));
    }

    public function test_a_member_does_not_open_it(): void
    {
        $this->actingAs(Member::factory()->create())->get('/admin/site-report')->assertForbidden();
    }
}
