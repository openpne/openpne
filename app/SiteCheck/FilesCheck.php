<?php

declare(strict_types=1);

namespace App\SiteCheck;

use App\Support\SchedulerMark;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/** What the disk and the files of a site say, which its settings do not. */
final class FilesCheck
{
    /** Below this a day of pictures or one backup may be what fills the disk. */
    public const LOW_BYTES = 200 * 1024 * 1024;

    /** Larger than what a file system may keep in the entry itself. */
    private const TRIED_BYTES = 64 * 1024;

    /** The directories hold a file for each picture, so a large site is judged by the first of them. */
    private const LOOKED_AT = 20_000;

    /** Cron calls the scheduler every few minutes, so a day without it is no delay. */
    private const SCHEDULER_SILENT_SECONDS = 86_400;

    public function __construct(private readonly SiteLayout $layout) {}

    /** @return list<Finding> */
    public function run(): array
    {
        return array_values(array_filter([
            ...$this->room(),
            $this->others(),
            $this->scheduler(),
        ]));
    }

    /** @return list<Finding> */
    private function room(): array
    {
        $directories = [$this->layout->storage.'/framework'];
        $name = (string) config('database.default');
        $database = (string) config("database.connections.{$name}.database");
        if (config("database.connections.{$name}.driver") === 'sqlite' && is_file($database)) {
            $directories[] = dirname($database);
        }

        $findings = [];
        foreach ($directories as $directory) {
            // One that this account may not write to has a line of its own.
            if (! is_dir($directory) || ! is_writable($directory)) {
                continue;
            }
            if (! self::takesAFile($directory)) {
                $findings[] = Finding::fail('disk.room', 'disk_full', ['path' => $directory]);

                continue;
            }
            // Some hosts switch it off.
            $free = function_exists('disk_free_space') ? @disk_free_space($directory) : false;
            if ($free !== false && $free < self::LOW_BYTES) {
                $findings[] = Finding::warn('disk.room', 'disk_low', ['path' => $directory, 'free' => (int) floor($free / 1048576).'M']);
            }
        }

        return $findings === [] ? [Finding::ok('disk.room', 'disk_room')] : array_slice($findings, 0, 1);
    }

    /** Asked by writing, as the free space tells neither of a disk out of inodes nor of an account's quota. */
    private static function takesAFile(string $directory): bool
    {
        $path = $directory.'/openpne-check-'.bin2hex(random_bytes(16)).'.txt';
        try {
            return @file_put_contents($path, random_bytes(self::TRIED_BYTES)) === self::TRIED_BYTES;
        } finally {
            @unlink($path);
        }
    }

    /** What a command run as another user left behind. */
    private function others(): ?Finding
    {
        $where = null;
        $count = 0;
        $seen = 0;
        // The sign-in keys lie in storage/ itself and may be closed even to their owner's writing.
        foreach (['logs', 'framework', 'app'] as $directory) {
            $root = $this->layout->storage.'/'.$directory;
            if (! is_dir($root) || ! is_readable($root)) {
                continue;
            }
            try {
                $files = new RecursiveIteratorIterator(
                    new RecursiveCallbackFilterIterator(
                        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                        static fn (SplFileInfo $file): bool => ! $file->isLink() && $file->getFilename() !== '.gitignore',
                    ),
                    RecursiveIteratorIterator::SELF_FIRST,
                    RecursiveIteratorIterator::CATCH_GET_CHILD,
                );
                foreach ($files as $file) {
                    if (++$seen > self::LOOKED_AT) {
                        break 2;
                    }
                    // Gone since it was listed, as a session or a cached value is.
                    if (! $file->isWritable() && file_exists($file->getPathname())) {
                        $count++;
                        // The name of a session's file is its ID.
                        $where ??= $file->isDir() ? $file->getPathname() : $file->getPath();
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $count === 0
            ? null
            : Finding::fail('files.others', 'files_others', ['count' => $count, 'path' => $where, 'base' => $this->layout->storage]);
    }

    /** Only where it once ran: a host without cron needs none. */
    private function scheduler(): ?Finding
    {
        $ran = SchedulerMark::ranAt($this->layout->storage);
        if ($ran === null) {
            return null;
        }
        $silent = time() - $ran;

        return $silent < self::SCHEDULER_SILENT_SECONDS
            ? Finding::ok('schedule.ran', 'schedule_ran')
            : Finding::warn('schedule.ran', 'schedule_silent', ['days' => intdiv($silent, 86_400), 'path' => SchedulerMark::path($this->layout->storage)]);
    }
}
