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
    private const COMMANDS = ['optimize', 'config:cache', 'route:cache', 'event:cache'];

    /** What the files were when the running command began: changed since, the caches it makes are already old. */
    private static ?string $before = null;

    /** Called while the application is being made, so nothing of the framework can be used but its paths. */
    public static function dropStale(Application $app): void
    {
        // One cut short, by a full disk or a copy that broke off, stops every page and every command, `optimize` itself included.
        if (array_filter(self::paths($app), self::cutShort(...)) !== []) {
            self::drop($app);

            return;
        }
        // These two the framework makes again by itself.
        foreach ([$app->getCachedPackagesPath(), $app->getCachedServicesPath()] as $path) {
            if (self::cutShort($path)) {
                @unlink($path);
            }
        }

        $stamp = @file_get_contents(self::stampPath($app));

        // Caches without a stamp are for whoever made them to renew. Without a .env to read, where it was left out on
        // purpose or an editor is saving it, they are all the site has.
        if ($stamp === false || $stamp === self::stamp($app) || (string) @file_get_contents(self::envPath($app)) === '') {
            return;
        }

        self::drop($app);
    }

    private static function drop(Application $app): void
    {
        foreach (self::paths($app) as $path) {
            @unlink($path);
        }

        // One this account may not remove is left for the next that may.
        if (array_filter(self::paths($app), is_file(...)) === []) {
            @unlink(self::stampPath($app));
        }
    }

    /** Each of them ends with a statement. One made within the last seconds may be being written. */
    private static function cutShort(string $path): bool
    {
        $size = @filesize($path);

        return $size !== false && (int) @filemtime($path) < time() - 10 && ! str_ends_with(rtrim((string) @file_get_contents($path, offset: max(0, $size - 16))), ';') && is_readable($path);
    }

    public static function listen(Dispatcher $events, Application $app): void
    {
        // At the start too: a command that is killed half way leaves caches that are watched.
        $events->listen(function (CommandStarting $event) use ($app): void {
            if (in_array($event->command, self::COMMANDS, true)) {
                self::$before = self::stamp($app);
                @file_put_contents(self::stampPath($app), self::$before);
            }
        });

        $events->listen(function (CommandFinished $event) use ($app): void {
            if (self::$before !== null && in_array($event->command, self::COMMANDS, true)) {
                @file_put_contents(self::stampPath($app), self::$before);
                self::$before = null;
            }
        });
    }

    /** The content of `.env`, as a copy put back may be older than the cache, and the time and size of the source. */
    private static function stamp(Application $app): string
    {
        $base = $app->basePath();
        $sources = [
            // One for the APP_ENV of the server is read in place of .env.
            ...glob(self::envPath($app).'.*') ?: [],
            ...glob($base.'/config/*.php') ?: [],
            ...glob($base.'/routes/*.php') ?: [],
            ...glob($base.'/bootstrap/*.php') ?: [],
            // Its screens have routes made from them.
            $base.'/app/Admin/AdminApp.php',
            ...glob($base.'/app/Providers/{,*/}*.php', GLOB_BRACE) ?: [],
            ...glob($base.'/app/Listeners/{,*/}*.php', GLOB_BRACE) ?: [],
            // The sign-in of outside apps has its routes only where there are keys (PassportKeys).
            ...glob($app->storagePath('oauth-*.key')) ?: [],
            $base.'/vendor/composer/installed.php',
            $base.'/'.ReleaseMarker::FILE,
        ];

        $seen = (string) @file_get_contents(self::envPath($app));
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
        ];
    }

    private static function envPath(Application $app): string
    {
        return $app->environmentPath().'/.env';
    }

    /** Beside the settings, wherever APP_CONFIG_CACHE puts them, so that sites that share this code keep one each. */
    private static function stampPath(Application $app): string
    {
        $config = $app->getCachedConfigPath();
        $name = basename($config, '.php');

        return dirname($config).'/openpne-stamp'.($name === 'config' ? '' : '-'.$name);
    }
}
