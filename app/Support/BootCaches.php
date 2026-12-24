<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;

/**
 * What `php artisan optimize` keeps, the settings and the routes among it, goes away by itself once `.env` or a file it
 * was made from has changed (docs/internals/runtime.md, "Cached settings and routes").
 */
final class BootCaches
{
    /** Each of them replaces a cache, or all of them. */
    private const COMMANDS = ['optimize', 'config:cache', 'route:cache', 'event:cache', 'filament:cache-components'];

    /** What the files were when the running command began: changed since, the caches it makes are already old. */
    private static ?string $before = null;

    /** Called while the application is being made, so nothing of the framework can be used but its paths. */
    public static function dropStale(Application $app): void
    {
        $stamp = @file_get_contents(self::stampPath($app));

        // Without one the caches are as old as whoever made them left them, or a command is making them now.
        if ($stamp === false || $stamp === self::stamp($app)) {
            return;
        }

        foreach ([...self::paths($app), self::stampPath($app)] as $path) {
            @unlink($path);
        }
    }

    public static function listen(Dispatcher $events, Application $app): void
    {
        $events->listen(function (CommandStarting $event) use ($app): void {
            if (in_array($event->command, self::COMMANDS, true)) {
                @unlink(self::stampPath($app));
                self::$before = self::stamp($app);
            }
        });

        $events->listen(function (CommandFinished $event) use ($app): void {
            if (self::$before === null || ! in_array($event->command, self::COMMANDS, true)) {
                return;
            }

            self::closeAsEnv($app->getCachedConfigPath(), $app->environmentFilePath());
            file_put_contents(self::stampPath($app), self::$before);
            self::$before = null;
        });
    }

    /** The cached settings hold the passwords of `.env`: whoever cannot read the one cannot read the other. */
    private static function closeAsEnv(string $config, string $env): void
    {
        // With another owner or group the web may read `.env` by a right it would lose here.
        if (is_file($config) && is_file($env) && fileowner($config) === fileowner($env) && filegroup($config) === filegroup($env)) {
            @chmod($config, fileperms($config) & fileperms($env) & 0777);
        }
    }

    /** The content of `.env`, as a copy put back may be older than the cache, and the time and size of the source. */
    private static function stamp(Application $app): string
    {
        $base = $app->basePath();
        $sources = [
            ...glob($base.'/config/*.php') ?: [],
            ...glob($base.'/routes/*.php') ?: [],
            ...glob($base.'/bootstrap/*.php') ?: [],
            ...glob($base.'/app/Filament/*') ?: [],
            ...glob($base.'/app/Listeners/{,*/}*.php', GLOB_BRACE) ?: [],
            $base.'/vendor/composer/installed.php',
            $base.'/'.ReleaseMarker::FILE,
        ];

        $seen = (string) @file_get_contents($app->environmentFilePath());
        foreach ($sources as $path) {
            $seen .= "\n".$path.' '.@filemtime($path).' '.@filesize($path);
        }

        return hash('sha256', $seen);
    }

    /** @return list<string> */
    private static function paths(Application $app): array
    {
        return [
            $app->getCachedConfigPath(),
            $app->getCachedRoutesPath(),
            $app->getCachedEventsPath(),
            // Filament has `optimize` list the panel's screens too: with one gone since, every page of the site fails.
            $app->bootstrapPath('cache/filament/panels/admin.php'),
        ];
    }

    private static function stampPath(Application $app): string
    {
        return $app->bootstrapPath('cache/openpne-stamp');
    }
}
