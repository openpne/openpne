<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\PruneNotifications;
use Illuminate\Console\Command;

class PruneNotificationsCommand extends Command
{
    protected $signature = 'openpne:prune-notifications';

    protected $description = 'Delete notifications read 90 days ago or left unread for 180';

    public function handle(): int
    {
        $this->info(PruneNotifications::run()['removed'].' rows removed.');

        return self::SUCCESS;
    }
}
