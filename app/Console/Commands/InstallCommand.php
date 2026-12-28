<?php

namespace App\Console\Commands;

use App\Auth\PassportKeys;
use App\Database\DatabaseServer;
use App\Database\DatabaseServerProbe;
use App\Services\SnsSettingService;
use App\Setup\SiteSize;
use Database\Seeders\InstallSeeder;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

class InstallCommand extends Command
{
    protected $signature = 'openpne:install {--large : For a site of more than about 100 members: its talks start by notifying of mentions and replies only}';

    protected $description = 'Create the schema and the initial data of a new site';

    private const PROBE = 'openpne_install_probe';

    public function handle(DatabaseServerProbe $servers, SnsSettingService $settings): int
    {
        $connection = DB::connection();
        $server = $this->server($servers, $connection->getConfig());
        if ($server?->supported() === false) {
            return $this->refuse('setup.db_server_old', ['server' => $server->name(), 'path' => $this->laravel->environmentFilePath(), 'minimum' => $server->minimum(), ...DatabaseServer::minimums()]);
        }
        // The driver DB_CONNECTION names, as setup and check read it.
        if ($server !== null && $server->driver() !== config('database.connections.'.$connection->getName().'.driver')) {
            return $this->refuse('setup.db_driver', ['server' => $server->name(), 'driver' => $server->driver(), 'path' => $this->laravel->environmentFilePath()]);
        }
        // The driver migrate runs on, which a DB_URL scheme sets over DB_CONNECTION's.
        if ($server !== null && $server->driver() !== $connection->getDriverName()) {
            return $this->refuse('install.db_url', ['server' => $server->name(), 'live' => $connection->getDriverName(), 'driver' => $server->driver(), 'path' => $this->laravel->environmentFilePath()]);
        }

        if ($connection->getDriverName() !== config('database.connections.'.$connection->getName().'.driver')) {
            return $this->refuse('install.db_url_other', ['live' => $connection->getDriverName(), 'driver' => (string) config('database.connections.'.$connection->getName().'.driver'), 'path' => $this->laravel->environmentFilePath()]);
        }
        $this->spreadUrl($connection);

        // Both return FAILURE rather than throwing when refused, so each exit code is checked.
        if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
            return self::FAILURE;
        }
        if ($this->call('db:seed', ['--class' => InstallSeeder::class, '--force' => true]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        if ($this->option('large') && ! SiteSize::Large->start($settings)) {
            $this->warn('--large changed nothing, as the site has members already. "Talk notification default" in the admin panel is the same choice.');
        }

        $this->makeSignInKeys();

        $this->info('OpenPNE is installed. Next: php artisan openpne:admin:invite <email> prints the registration link for the first administrator.');

        return self::SUCCESS;
    }

    /** An AI client signs in only where there are keys. A site works without them, so a host that cannot make them still has one. */
    private function makeSignInKeys(): void
    {
        // Files it cannot use may be good ones of another account's; openpne:check says what to do about them.
        if (PassportKeys::present() || PassportKeys::unusable()) {
            return;
        }

        try {
            $made = $this->call('passport:keys') === self::SUCCESS;
        } catch (Throwable $e) {
            // A function the host switched off is an Error.
            $this->error(OutputFormatter::escape($e->getMessage()));
            $made = PassportKeys::present();
        }
        if (! $made) {
            $this->warn(OutputFormatter::escape(CheckCommand::translate('setup.sign_in_keys_failed', [], $this->locale())));
        }
    }

    /** migrate makes a missing database by clearing the connection's `database`, which a database named in `url` would win over. */
    private function spreadUrl(Connection $connection): void
    {
        $key = 'database.connections.'.$connection->getName();
        if (! filled(config($key.'.url'))) {
            return;
        }

        // Not purged: the cache store holds this connection, and would reopen it inside the seeder's transaction.
        config([$key => [...$connection->getConfig(), 'url' => null]]);
    }

    /**
     * Asked through a session naming no database, as migrate creates a database that is missing.
     * Null for a connection other than MySQL or MariaDB, or where the probe fails, leaving the failure to migrate to report.
     *
     * @param  array<string, mixed>  $config
     */
    private function server(DatabaseServerProbe $servers, array $config): ?DatabaseServer
    {
        config(['database.connections.'.self::PROBE => [...$config, 'name' => self::PROBE, 'url' => null, 'database' => null]]);
        try {
            return $servers->behind(self::PROBE);
        } catch (Throwable) {
            return null;
        } finally {
            DB::purge(self::PROBE);
        }
    }

    /** @param array<string, string> $replace */
    private function refuse(string $key, array $replace): int
    {
        $this->error(OutputFormatter::escape(CheckCommand::translate($key, $replace, $this->locale())));

        return self::FAILURE;
    }

    private function locale(): string
    {
        return CheckCommand::shellLocale() ?? (config('app.locale') === 'ja' ? 'ja' : 'en');
    }
}
