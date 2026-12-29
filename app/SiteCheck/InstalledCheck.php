<?php

declare(strict_types=1);

namespace App\SiteCheck;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\PassportKeys;
use App\Console\ScheduleOffset;
use App\Database\DatabaseServer;
use App\Database\DatabaseServerProbe;
use App\Features\PasswordHelp\PasswordHelp;
use App\Models\Member;
use App\Support\Feature;
use App\Support\ReadOnlySite;
use App\Support\SiteMail;
use Database\Seeders\InstallSeeder;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Laravel\Passport\Passport;
use Throwable;

/** What the command line can tell about a site whose `.env` exists; never prints a secret's value. */
final class InstalledCheck
{
    public function __construct(
        private readonly SiteLayout $layout,
        private readonly Migrator $migrator,
        private readonly DatabaseServerProbe $servers,
        private readonly SqliteSupport $sqlite,
        private readonly PhpCommand $php,
        private readonly SettingsCheck $settings,
    ) {}

    /** @return list<Finding> */
    public function run(): array
    {
        if (self::envUnreadable($this->layout)) {
            return [self::unreadableEnv($this->layout)];
        }

        return array_values(array_filter([
            $this->envFile(),
            $this->settings->environment(),
            $this->settings->debug(),
            filled(config('app.key'))
                ? Finding::ok('app.key', 'app_key')
                : Finding::fail('app.key', 'app_key_missing', ['php' => $this->php->word()]),
            $this->settings->appUrl(),
            $this->settings->sessionDomain(),
            $this->settings->log(),
            $this->settings->redis(),
            ...$this->database(),
            $this->maintenance(),
            ReadOnlySite::declared() ? Finding::warn('site.read_only', 'site_read_only', ['php' => $this->php->word()]) : null,
            file_exists($this->layout->base.'/.htaccess')
                ? Finding::ok('tree.htaccess', 'tree_htaccess')
                : Finding::fail('tree.htaccess', 'tree_htaccess_missing', ['path' => $this->layout->base]),
            ...$this->dataDirectory(),
            ...(new FilesCheck($this->layout))->run(),
            $this->settings->queue(),
            $this->settings->failedJobs($this->php->word()),
            $this->scheduleOffset(),
            ...$this->mail(),
            $this->bootCaches(),
        ]));
    }

    /** Whether every setting this process has is a default, which none of the other lines may then judge. */
    public static function envUnreadable(SiteLayout $layout): bool
    {
        return ! is_readable($layout->envFile) && ! app()->configurationIsCached();
    }

    public static function unreadableEnv(SiteLayout $layout): Finding
    {
        return Finding::fail('env.readable', 'env_unreadable', ['path' => $layout->envFile]);
    }

    /** @return list<Finding> */
    private function mail(): array
    {
        $mail = $this->settings->mail();
        if ($mail->verdict !== Verdict::Ok || ! SiteMail::enabled()) {
            return [$mail];
        }
        $refused = [];
        foreach (MailTest::mailers() as $mailer) {
            $reason = app(MailTest::class)->refusal($mailer);
            if ($reason !== null) {
                $refused[] = Finding::fail('mail', 'mail_refused', ['reason' => $reason, 'php' => $this->php->word()]);
            }
        }

        return $refused === [] ? [$mail] : $refused;
    }

    /** A copy to develop on has no use for them. */
    private function bootCaches(): ?Finding
    {
        if (! app()->isProduction()) {
            return null;
        }

        return app()->configurationIsCached() && app()->routesAreCached()
            ? Finding::ok('site.optimized', 'site_optimized')
            : Finding::warn('site.optimized', 'site_not_optimized', ['php' => $this->php->word()]);
    }

    private function maintenance(): ?Finding
    {
        try {
            $down = app()->isDownForMaintenance();
        } catch (Throwable) {
            // The cache driver keeps it in a store that may be the database, whose own line says what is wrong.
            return null;
        }

        return $down ? Finding::warn('site.maintenance', 'site_maintenance', ['php' => $this->php->word()]) : null;
    }

    /** Whether APP_URL is what the web part can fetch: https, a host, and nothing after it. */
    public static function usableAppUrl(string $url): bool
    {
        return self::appUrlPath($url) === '';
    }

    /** Whether APP_URL would be usable but for a path after the host. */
    public static function subpathAppUrl(string $url): bool
    {
        return ! in_array(self::appUrlPath($url), [null, ''], true);
    }

    /** The path after the host of an https URL without a query, fragment or user, '' for none; null for any other URL. */
    private static function appUrlPath(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === ''
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
            return null;
        }
        $path = $parts['path'] ?? '';

        return $path === '/' ? '' : $path;
    }

    private function envFile(): Finding
    {
        $mode = fileperms($this->layout->envFile) & 0o777;

        return ($mode & 0o077) === 0
            ? Finding::ok('env.mode', 'env_mode')
            : Finding::fail('env.mode', 'env_mode_open', ['mode' => sprintf('%o', $mode), 'path' => $this->layout->envFile]);
    }

    /** A URL with a user in it may carry a password, so only a URL without one is repeated. */
    public static function shownUrl(string $url): string
    {
        return parse_url($url, PHP_URL_USER) === null ? $url : '…';
    }

    /** @return list<Finding> */
    private function database(): array
    {
        $name = (string) config('database.default');
        $driver = (string) config("database.connections.{$name}.driver");
        if ($driver === 'sqlite') {
            $findings = $this->sqliteBackup();
        } else {
            $tool = BackupTools::mysql();
            $findings = [
                $tool !== null
                    ? Finding::ok('db.backup_tool', 'db_backup_tool', ['path' => $tool])
                    : Finding::fail('db.backup_tool', 'db_backup_tool_mysql'),
            ];
        }

        $server = $live = null;
        DatabaseHealth::waitBriefly($name);
        try {
            $live = DB::connection($name)->getDriverName();
            $server = $this->servers->behind($name);
            DB::connection()->getPdo();
            DatabaseHealth::waitBrieflyOn(DB::connection());
        } catch (Throwable $e) {
            return [DatabaseHealth::refusal($e), ...self::server($server, $driver, $live), ...$findings];
        }
        $findings = [Finding::ok('db.connect', 'db_connect', ['connection' => $name]), ...self::server($server, $driver, $live), ...$findings];

        try {
            if (! $this->migrator->repositoryExists()) {
                return [...$findings, Finding::fail('db.migrations', 'db_not_installed', ['php' => $this->php->word()])];
            }
            $files = $this->migrator->getMigrationFiles([database_path('migrations'), ...$this->migrator->paths()]);
            $ran = $this->migrator->getRepository()->getRan();
            $pending = count(array_diff(array_keys($files), $ran));
            $ahead = array_values(array_diff($ran, array_keys($files)));
            if ($pending > 0) {
                $findings[] = Finding::fail('db.migrations', 'db_migrations_pending', ['count' => $pending]);
            }
            // No migration a release shipped is taken out of a later one, so these are a later release's or the
            // site's own (docs/internals/runtime.md, "Site check").
            if ($ahead !== []) {
                $findings[] = Finding::fail('db.ahead', 'db_migrations_ahead', ['count' => count($ahead), 'last' => $ahead[array_key_last($ahead)]]);
            }
            $health = new DatabaseHealth;
            if ($pending === 0 && $ahead === []) {
                $findings[] = Finding::ok('db.migrations', 'db_migrations');
                $findings[] = $health->tables();
            }
            $whole = $health->whole();
            $findings[] = $whole;
            $findings[] = $whole?->message === 'db_locked' ? null : $health->writes();
            $findings[] = $health->packet();

            $seeded = false;
            foreach (InstallSeeder::GUARD_TABLES as $table) {
                $seeded = $seeded || (Schema::hasTable($table) && DB::table($table)->exists());
            }
            $findings[] = $seeded
                ? Finding::ok('db.initial', 'db_initial')
                : Finding::fail('db.initial', 'db_initial_missing', ['php' => $this->php->word()]);
            // The tables these read are whole only then.
            if ($seeded && $pending === 0) {
                $findings = [...$findings, $this->settings->siteName(), $this->settings->administratorAddress(), $this->administrator(), $health->key(), ...$this->signInKeys(), ...array_filter([$this->settings->proxySignIn()]), ...$this->settings->signInProviders(), ...$this->settings->registeringProviders(), ...$this->settings->watchedProviders(), $this->settings->externalSignInOnly(), $this->unprepared()];
            }
        } catch (Throwable $e) {
            $findings[] = DatabaseHealth::locked($e) ?? Finding::unknown('db.migrations', 'db_unreadable', ['reason' => self::reason($e)]);
        }

        return array_values(array_filter($findings));
    }

    /** Never a warning, as nobody but those members can prepare. */
    private function unprepared(): ?Finding
    {
        $count = PasswordHelp::unpreparedMembers();
        if ((SiteMail::enabled() || ExternalSignInOnly::inForce()) && $count === 0) {
            return null;
        }

        return $count === 0
            ? Finding::ok('site.unprepared', 'site_prepared')
            : Finding::ok('site.unprepared', 'site_unprepared', ['count' => $count, 'php' => $this->php->word()]);
    }

    /** @return list<Finding> */
    private function signInKeys(): array
    {
        // A directory this account cannot look into has a line of its own.
        $directory = dirname(Passport::keyPath('oauth-private.key'));
        if (! Feature::Mcp->enabled() || (is_dir($directory) && ! is_executable($directory))) {
            return [];
        }

        return [match (true) {
            PassportKeys::present() => Finding::ok('mcp.keys', 'mcp_keys'),
            PassportKeys::unusable() => Finding::warn('mcp.keys', 'mcp_keys_unusable', ['php' => $this->php->word(), 'path' => dirname(Passport::keyPath('oauth-private.key'))]),
            default => Finding::warn('mcp.keys', 'mcp_keys_missing', ['php' => $this->php->word()]),
        }];
    }

    private function administrator(): Finding
    {
        $exists = Member::query()
            ->whereNotNull('admin_granted_at')
            ->whereNull('owner_member_id')
            ->where('is_login_rejected', false)
            ->exists();

        return $exists
            ? Finding::ok('site.administrator', 'site_administrator')
            : Finding::warn('site.administrator', 'site_administrator_missing', ['php' => $this->php->word()]);
    }

    /**
     * The copy is not tried, as it takes as long and as much disk as the database.
     *
     * @return list<Finding>
     */
    private function sqliteBackup(): array
    {
        $findings = [
            $this->sqlite->hasExtension()
                ? Finding::ok('db.backup_tool', 'db_backup_sqlite', ['php' => $this->php->word()])
                : Finding::fail('db.backup_tool', 'db_backup_sqlite_missing', ['php' => $this->php->word()]),
        ];
        $version = $this->sqlite->libraryVersion();
        if ($version !== null && version_compare($version, SqliteSupport::LIBRARY_MINIMUM, '<')) {
            $findings[] = Finding::fail('db.sqlite', 'db_sqlite_old', ['version' => $version, 'minimum' => SqliteSupport::LIBRARY_MINIMUM]);
        }

        return $findings;
    }

    /**
     * @param  string|null  $live  the driver the connection runs on, which a DB_URL scheme sets over DB_CONNECTION's
     * @return list<Finding>
     */
    private static function server(?DatabaseServer $server, string $driver, ?string $live): array
    {
        return match (true) {
            $server?->supported() === false => [Finding::fail('db.server', 'db_server_old', ['server' => $server->name(), 'minimum' => $server->minimum()])],
            $server !== null && $server->driver() !== $driver => [Finding::fail('db.server', 'db_server_driver', ['server' => $server->name(), 'driver' => $server->driver(), 'current' => $driver])],
            $live !== null && $live !== $driver => [Finding::fail('db.url', 'db_url_driver', ['live' => $live, 'current' => $driver])],
            default => [],
        };
    }

    /** @return list<Finding> */
    private function dataDirectory(): array
    {
        $directory = $this->layout->dataDirectory();
        if (! is_dir($directory)) {
            return [];
        }

        $mode = fileperms($directory) & 0o777;
        $findings = [
            is_file($directory.'/.htaccess') && is_readable($directory.'/.htaccess') && SiteLayout::denies(File::get($directory.'/.htaccess'))
                ? Finding::ok('data.htaccess', 'data_htaccess')
                : Finding::fail('data.htaccess', 'data_htaccess_missing', ['path' => $directory]),
            ($mode & 0o077) === 0
                ? Finding::ok('data.mode', 'data_mode')
                : Finding::fail('data.mode', 'data_mode_open', ['mode' => sprintf('%o', $mode), 'path' => $directory]),
        ];

        $name = (string) config('database.default');
        if (in_array(config("database.connections.{$name}.driver"), ['mysql', 'mariadb'], true)) {
            $findings[] = $this->mysqlOptionFile($name);
        }

        return $findings;
    }

    private function mysqlOptionFile(string $connection): Finding
    {
        $file = $this->layout->mysqlOptionFile();
        if (! file_exists($file)) {
            return Finding::fail('data.mysql_options', 'data_mysql_options_missing', ['path' => $file]);
        }
        $mode = fileperms($file) & 0o777;
        if (($mode & 0o077) !== 0) {
            return Finding::fail('data.mysql_options', 'data_mysql_options_open', ['mode' => sprintf('%o', $mode), 'path' => $file]);
        }
        $tool = BackupTools::mysql();
        if ($tool === null) {
            return Finding::unknown('data.mysql_options', 'data_mysql_options_no_tool');
        }
        if (! function_exists('proc_open')) {
            return Finding::unknown('data.mysql_options', 'data_mysql_options_no_proc_open');
        }

        // The option file's own path must come first: the dump tools read it nowhere else.
        $result = Process::timeout(120)->run([
            $tool, '--defaults-extra-file='.$file, '--no-data', '--single-transaction', '--no-tablespaces',
            (string) config("database.connections.{$connection}.database"),
        ]);

        return $result->successful()
            ? Finding::ok('data.mysql_options', 'data_mysql_options')
            : Finding::fail('data.mysql_options', 'data_mysql_options_refused', ['reason' => self::firstLine($result->errorOutput())]);
    }

    private function scheduleOffset(): ?Finding
    {
        try {
            $minutes = ScheduleOffset::minutes(config('openpne.schedule.offset_minutes'));
        } catch (InvalidArgumentException) {
            return Finding::fail('schedule.offset', 'schedule_offset_invalid', [
                'env' => ScheduleOffset::ENV,
                'max' => ScheduleOffset::MAX_MINUTES,
            ]);
        }

        return $minutes === 0 ? null : Finding::ok('schedule.offset', 'schedule_offset', ['minutes' => $minutes]);
    }

    /** An exception's first line, with the database password taken out wherever a driver repeated it. */
    public static function reason(Throwable $e): string
    {
        return self::firstLine($e->getMessage());
    }

    /** A command's first line of output, the database password taken out as in reason(). */
    public static function firstLine(string $text): string
    {
        $line = trim((string) strtok(trim($text), "\n"));
        $password = (string) config('database.connections.'.config('database.default').'.password');
        if ($password !== '') {
            $line = str_replace($password, '…', $line);
        }

        return mb_strimwidth($line, 0, 300, '…');
    }
}
