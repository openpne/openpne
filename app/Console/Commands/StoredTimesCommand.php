<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Database\InstantColumns;
use App\Database\TimesToUtc;
use Illuminate\Console\Command;
use Illuminate\Database\SQLiteDatabaseDoesNotExistException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read before an update across the move, from the new release's directory: it changes nothing. */
class StoredTimesCommand extends Command
{
    protected $signature = 'openpne:stored-times';

    protected $description = 'Show in which time zone the times in the database are read';

    public function handle(): int
    {
        $times = new TimesToUtc(DB::connection(), InstantColumns::TABLES);
        $this->line('The site\'s time zone (APP_TIMEZONE): '.config('app.timezone'));

        try {
            DB::connection()->getPdo();
        } catch (SQLiteDatabaseDoesNotExistException $e) {
            $this->error("There is no database at {$e->path}.");
            $this->line('A release that is not in place yet does not hold the site\'s SQLite database. Name the one the site uses:');
            $this->line('DB_DATABASE=/path/to/site/database/database.sqlite php artisan openpne:stored-times');

            return self::FAILURE;
        }

        if (! Schema::hasTable('migrations')) {
            $this->line('The database has no tables yet. The times will be stored in UTC from the start.');

            return self::SUCCESS;
        }

        $from = $times->begunIn();
        $unfinished = $times->unfinished();
        if ($unfinished !== null) {
            $this->line("Some of the times are in UTC and some are not yet, read as {$from}. Run `php artisan {$unfinished}` to finish: it keeps to {$from}, whatever .env says now.");

            return self::SUCCESS;
        }

        if ($times->isMoved()) {
            $this->line('The times are stored in UTC'.($from === null ? '.' : ", read as {$from} when they moved."));

            return self::SUCCESS;
        }

        $newest = $times->newest();
        $this->line('The times are not in UTC yet. `php artisan migrate` will read them as: '.TimesToUtc::readAs());
        if ($newest !== null) {
            $this->line("The newest of them: {$newest->toDateTimeString()}, {$newest->locale('en')->diffForHumans()}.");
            $this->line('If that is not when the site was last written to, APP_TIMEZONE is not the zone they were written in: put that right before migrating.');
        }

        return self::SUCCESS;
    }
}
