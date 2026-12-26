<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Database\NeedsTheSiteDown;
use App\Database\RunsAfterTheSwitch;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\SQLiteDatabaseDoesNotExistException;
use Illuminate\Support\Facades\DB;

/** Run from the new release's directory while the last release still serves the site. */
class MigrateBeforeSwitchCommand extends Command
{
    /** The last release failed its own tests on a database that had these. They were written before the marks. */
    private const NEED_THE_SITE_DOWN = [
        '2026_12_02_000002_drop_mfa_reset_requests_table',
        '2026_12_24_000007_choose_talk_notifications_by_room',
        '2026_12_25_000001_drop_parent_id_from_group_categories',
        '2026_12_25_000002_read_less_from_the_disk',
        '2026_12_27_000001_store_times_in_utc',
    ];

    protected $signature = 'openpne:migrate-before-switch {--check : Only say whether the update can be made with the site open}';

    protected $description = 'Run the migrations the last release can run on, before this release takes its place';

    public function handle(Migrator $migrator): int
    {
        try {
            // Asked for first: a query wraps the exception.
            DB::connection()->getPdo();
            if (! $migrator->repositoryExists()) {
                $this->error('The database holds no site yet.');

                return self::FAILURE;
            }
        } catch (SQLiteDatabaseDoesNotExistException $e) {
            $this->error("There is no database at {$e->path}.");
            $this->line('A release that is not in place yet does not hold the site\'s SQLite database. Name the one the site uses, not a copy:');
            $this->line('DB_DATABASE=/path/to/site/database/database.sqlite php artisan openpne:migrate-before-switch');

            return self::FAILURE;
        }

        $before = $after = $down = [];
        foreach ($this->pending($migrator) as $name => [$path, $migration]) {
            if ($migration instanceof NeedsTheSiteDown || in_array($name, self::NEED_THE_SITE_DOWN, true)) {
                $down[] = $name;
            } elseif ($migration instanceof RunsAfterTheSwitch) {
                $after[] = $name;
            } else {
                $before[$name] = $path;
            }
        }

        if ($down !== []) {
            $this->error('This update needs the site down. Nothing was changed.');
            $this->line('Update in maintenance mode, because of:');
            $this->list($down);

            return self::FAILURE;
        }

        if ($this->option('check')) {
            $this->info('This update can be made with the site open.');
            $this->line('Before the switch:');
            $this->list(array_keys($before));
        } elseif ($before === []) {
            $this->info('Nothing to run before the switch.');
        } else {
            $result = $this->call('migrate', ['--force' => true, '--realpath' => true, '--path' => array_values($before)]);
            if ($result !== self::SUCCESS) {
                return $result;
            }
        }

        if ($after !== []) {
            $this->line('Once this release is in place and nothing of the last one runs, `php artisan migrate --force` runs:');
            $this->list($after);
        }

        return self::SUCCESS;
    }

    /**
     * As `migrate` finds and loads them, which it keeps to itself: the order of the paths decides between two files
     * of one name, and a migration may be a named class.
     *
     * @return array<string, array{string, object}>
     */
    private function pending(Migrator $migrator): array
    {
        return Closure::bind(function (): array {
            $files = $this->getMigrationFiles([...$this->paths(), database_path('migrations')]);
            $pending = [];
            foreach ($this->pendingMigrations($files, $this->getRepository()->getRan()) as $path) {
                $migration = $this->resolvePath($path);
                if (! $migration instanceof Migration || $migration->shouldRun()) {
                    $pending[$this->getMigrationName($path)] = [$path, $migration];
                }
            }

            return $pending;
        }, $migrator, Migrator::class)();
    }

    /** @param  list<string>  $names */
    private function list(array $names): void
    {
        foreach ($names === [] ? ['none'] : $names as $name) {
            $this->line('  '.$name);
        }
    }
}
