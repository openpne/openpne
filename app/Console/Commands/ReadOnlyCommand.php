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
            @unlink(ReadOnlySite::file());
            $this->line('The site takes writes again.');

            return self::SUCCESS;
        }
        if ($this->argument('state') !== 'on' || file_put_contents(ReadOnlySite::file(), '') === false) {
            return self::FAILURE;
        }
        $this->line('The site can be read, and nothing can be written.');

        return self::SUCCESS;
    }
}
