<?php

declare(strict_types=1);

namespace App\SiteReport;

use Carbon\CarbonImmutable;
use Composer\Autoload\ClassLoader;
use Throwable;

/**
 * The errors of the application's log, by their class and place alone: a message or an argument can hold what a member
 * wrote, so neither is read into the report. The log of security events is not opened.
 */
final readonly class LoggedErrors
{
    public const int DAYS = 7;

    public const int SHOWN = 10;

    private const int BYTES = 2_000_000;

    private const int FRAMES = 4;

    public function __construct(private Shown $shown) {}

    /**
     * The latest first; null where the log is kept in no file this can read.
     *
     * @return list<array{class: string, code: string|null, count: int, latest: string, places: list<string>}>|null
     */
    public function recent(): ?array
    {
        $files = self::files((string) config('logging.default'));
        if ($files === null) {
            return null;
        }

        $since = CarbonImmutable::now()->subDays(self::DAYS);
        $errors = [];
        $left = self::BYTES;
        foreach ($files as $file) {
            if ($left <= 0 || (int) @filemtime($file) < $since->getTimestamp()) {
                break;
            }
            if (! is_readable($file)) {
                return null;
            }
            $text = self::tail($file, $left);
            $left -= strlen($text);
            foreach (preg_split('/^(?=\[\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d)/m', $text) ?: [] as $entry) {
                $error = $this->read($entry, $since);
                if ($error === null) {
                    continue;
                }
                $key = json_encode([$error['class'], $error['code'], $error['places']]);
                $errors[$key] ??= [...$error, 'count' => 0];
                $errors[$key]['count']++;
                $errors[$key]['latest'] = max($errors[$key]['latest'], $error['latest']);
            }
        }
        usort($errors, static fn (array $a, array $b): int => $b['latest'] <=> $a['latest']);

        return array_slice($errors, 0, self::SHOWN);
    }

    /** @return array{class: string, code: string|null, latest: string, places: list<string>}|null */
    private function read(string $entry, CarbonImmutable $since): ?array
    {
        if (preg_match('/^\[([^\]]{19,32})\] [\w-]+\.(?:ERROR|CRITICAL|ALERT|EMERGENCY): /', $entry, $head) !== 1
            || preg_match('/\[object\] \((\\\\?[A-Za-z_][\w\\\\]*)\(code: [^)]{0,20}\): (.{0,200})/s', $entry, $object) !== 1) {
            return null;
        }
        try {
            $at = CarbonImmutable::parse($head[1]);
        } catch (Throwable) {
            return null;
        }
        // The log escapes a backslash as JSON does.
        $class = ltrim(str_replace('\\\\', '\\', $object[1]), '\\');
        if ($at->isBefore($since) || ! self::isErrorOfTheCode($class)) {
            return null;
        }

        $places = [];
        if (preg_match('/ at (\/[^\s:]+\.php):(\d+)\)\n\[stacktrace\]/', $entry, $thrown) === 1) {
            $places[] = $this->place($thrown[1], $thrown[2]);
        }
        preg_match_all('/^#\d+ (\/[^\s()]+\.php)\((\d+)\): /m', $entry, $frames, PREG_SET_ORDER);
        foreach ($frames as [, $file, $line]) {
            $place = $this->place($file, $line);
            if ($place !== null && preg_match('#^(?:vendor/|public/|artisan)#', $place) !== 1) {
                $places[] = $place;
            }
        }

        return [
            'class' => $class,
            'code' => Shown::code($object[2]),
            'latest' => $at->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i'),
            'places' => array_slice(array_values(array_unique(array_filter($places))), 0, self::FRAMES),
        ];
    }

    /**
     * A text a member wrote can look like a line of the log, so only a name the code has is shown. It is looked up and never
     * loaded, as loading runs the file a name leads to.
     */
    private static function isErrorOfTheCode(string $class): bool
    {
        if (preg_match('/^(?:[A-Za-z_]\w*\\\\)*[A-Za-z_]\w*$/', $class) !== 1) {
            return false;
        }

        return class_exists($class, false)
            ? is_subclass_of($class, Throwable::class)
            : preg_match('/(?:Exception|Error)$/', $class) === 1
                && array_any(ClassLoader::getRegisteredLoaders(), static fn (ClassLoader $loader): bool => $loader->findFile($class) !== false);
    }

    private function place(string $file, string $line): ?string
    {
        $file = $this->shown->sourceFile($file);

        return $file === null ? null : $file.':'.substr($line, 0, 6);
    }

    /** @return list<string>|null the newest first */
    private static function files(string $channel, int $depth = 0): ?array
    {
        $config = config("logging.channels.{$channel}");
        if (! is_array($config) || $depth > 3) {
            return null;
        }
        $path = (string) ($config['path'] ?? '');
        if ($path !== '' && ! is_readable(dirname($path))) {
            return null;
        }

        return match ($config['driver'] ?? null) {
            'single' => is_file($path) ? [$path] : [],
            'daily' => array_reverse(glob(preg_replace('/\.log$/', '', $path).'-????-??-??.log') ?: []),
            'stack' => array_reduce(
                (array) ($config['channels'] ?? []),
                static fn (?array $files, mixed $inner): ?array => $files ?? self::files(trim((string) $inner), $depth + 1),
            ),
            default => null,
        };
    }

    private static function tail(string $file, int $bytes): string
    {
        $size = (int) @filesize($file);

        return (string) @file_get_contents($file, offset: max(0, $size - $bytes), length: $bytes);
    }
}
