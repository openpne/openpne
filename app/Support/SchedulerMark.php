<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;

/** When the scheduler was last called, kept as the time of a file, so that openpne:check can tell cron that has stopped. */
final class SchedulerMark
{
    public static function listen(Dispatcher $events): void
    {
        $events->listen(function (CommandStarting $event): void {
            if (in_array($event->command, ['schedule:run', 'schedule:work'], true)) {
                @touch(self::path(storage_path()));
            }
        });
    }

    public static function path(string $storage): string
    {
        return $storage.'/framework/schedule-ran';
    }

    public static function ranAt(string $storage): ?int
    {
        clearstatcache(true, self::path($storage));

        return @filemtime(self::path($storage)) ?: null;
    }
}
