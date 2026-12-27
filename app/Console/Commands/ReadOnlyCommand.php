<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\ReadOnlySite;
use Illuminate\Console\Command;

class ReadOnlyCommand extends Command
{
    protected $signature = 'openpne:read-only {state : on or off}';

    protected $description = 'Keep the site open for reading while nothing can be written, as during an update';

    public function handle(): int
    {
        if ($this->argument('state') === 'off') {
            if (ReadOnlySite::declared() && ! @unlink(ReadOnlySite::file())) {
                $this->error('The site can still only be read: '.ReadOnlySite::file().' could not be removed. Run this as the user that owns it.');

                return self::FAILURE;
            }
            $this->line('The site takes writes again.');

            return self::SUCCESS;
        }
        if ($this->argument('state') !== 'on') {
            $this->error('Write on or off.');

            return self::FAILURE;
        }
        if (@file_put_contents(ReadOnlySite::file(), '') === false) {
            $this->error('Nothing has changed: '.ReadOnlySite::file().' could not be written.');

            return self::FAILURE;
        }
        $this->line('The site can be read, and nothing can be written.');

        return self::SUCCESS;
    }
}
