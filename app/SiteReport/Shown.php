<?php

declare(strict_types=1);

namespace App\SiteReport;

use App\SiteCheck\Finding;
use App\SiteCheck\SiteLayout;
use Illuminate\Support\Str;

/**
 * What of a value the report may show. Whatever nobody decided on is left out, as are the words of a server or a library,
 * which can quote anything (docs/internals/runtime.md, "Report for an AI").
 */
final readonly class Shown
{
    /** What fills a placeholder of the check's lines, by its name; one that is not here is left out. */
    public const array PLACEHOLDERS = [
        'url' => 'address', 'location' => 'address', 'hub' => 'address', 'issuer' => 'address', 'domains' => 'address',
        'reason' => 'code', 'status' => 'code',
        'path' => 'path', 'base' => 'path', 'public' => 'path', 'mysql' => 'path', 'php' => 'path',
        'list' => 'list', 'settings' => 'list',
        // Written in .env.
        'connection' => 'word', 'current' => 'word', 'driver' => 'word', 'live' => 'word', 'owns' => 'word', 'provider' => 'word', 'providers' => 'word', 'registers' => 'word', 'setting' => 'word', 'transport' => 'word', 'value' => 'word',
        'cap' => 'plain', 'cli' => 'plain', 'count' => 'plain', 'days' => 'plain',
        'env' => 'plain', 'fits' => 'plain', 'free' => 'plain', 'last' => 'plain', 'length' => 'plain', 'library' => 'plain',
        'mariadb_minimum' => 'plain', 'max' => 'plain', 'minimum' => 'plain', 'minutes' => 'plain', 'mode' => 'plain',
        'mysql_minimum' => 'plain', 'name' => 'plain', 'need_post' => 'plain', 'need_upload' => 'plain', 'needed' => 'plain',
        'post' => 'plain', 'sapi' => 'plain', 'seconds' => 'plain', 'server' => 'plain', 'size' => 'plain', 'upload' => 'plain',
        'version' => 'plain',
    ];

    public const string ADDRESS = '<address>';

    public const string LEFT_OUT = '<left out>';

    /** Where programs are on any host; elsewhere, /usr/home for one, the directories can name an account. */
    private const string SYSTEM_PATH = '#^/(?:(?:usr/(?:local/)?(?:php[\d.-]*/(?:[\d.]+/)?)?)?s?bin|opt/(?:alt|cpanel|plesk|remi)/[\w./-]+)/[\w.-]+$#';

    /** What a setting may hold besides the names in the configuration and a figure. */
    private const array WORDS = ['production', 'local', 'staging', 'testing', 'development', 'ja', 'en', 'true', 'false', 'gd', 'imagick', 'vips', 'imgproxy', 'file', 'cookie', 'database', 'redis', 'array', 'memcached', 'apc', 'dynamodb', 'null'];

    public function __construct(private SiteLayout $layout) {}

    public function finding(Finding $finding): Finding
    {
        $shown = [];
        foreach ($finding->replace as $name => $value) {
            $shown[$name] = match (self::PLACEHOLDERS[$name] ?? null) {
                'address' => self::ADDRESS,
                'code' => self::code((string) $value) ?? self::LEFT_OUT,
                'path' => $this->path((string) $value),
                'list' => implode(', ', array_map(fn (string $item): string => str_contains($item, '/') ? $this->path($item) : self::plain($item), explode(', ', (string) $value))),
                'word' => self::word((string) $value),
                'plain' => self::plain((string) $value),
                default => self::LEFT_OUT,
            };
        }

        return new Finding($finding->id, $finding->verdict, $finding->message, $shown);
    }

    /**
     * A value of .env, where a host or a password can stand on the wrong line: one the software knows, or a figure with
     * its unit.
     */
    public static function word(string $value): string
    {
        $known = in_array($value, self::WORDS, true) || in_array($value, timezone_identifiers_list(), true) || preg_match('/^-?\d{1,6}[KMG]?$/i', $value) === 1
            || array_any(
                ['database.connections', 'cache.stores', 'queue.connections', 'mail.mailers', 'filesystems.disks', 'logging.channels'],
                static fn (string $names): bool => array_key_exists($value, (array) config($names)),
            );

        return $known ? $value : self::LEFT_OUT;
    }

    /** A word or a figure: no address, path, or text of more than a few words. */
    public static function plain(string $value): string
    {
        return preg_match('/^[\w.,+()-]+(?: [\w.,+()-]+){0,3}$/', $value) === 1 && strlen($value) <= 100
            && filter_var($value, FILTER_VALIDATE_IP) === false ? $value : self::LEFT_OUT;
    }

    /** The number of an error at the start of its message, whose words can quote a query and so what a member wrote. */
    public static function code(string $message): ?string
    {
        return match (true) {
            preg_match('/^\d{3}$/', $message) === 1 => $message,
            preg_match('/^SQLSTATE\[(\w{5})\](?: \[(\d{1,5})\]|: [A-Za-z ,()-]{1,80}: (\d{1,5})\b)?/', $message, $sql) === 1 => trim("SQLSTATE[{$sql[1]}] ".(($sql[2] ?? '') ?: ($sql[3] ?? ''))),
            preg_match('/^cURL error \d{1,3}\b/', $message, $curl) === 1 => $curl[0],
            preg_match('/^(?:mysqldump|mariadb-dump): Got error: (\d{4,5}):/', $message, $dump) === 1 => 'error '.$dump[1],
            default => null,
        };
    }

    public function path(string $path): string
    {
        foreach (['<site>' => $this->layout->base, '<beside the site>' => $this->layout->parent()] as $name => $directory) {
            if ($path === $directory || ($directory !== '/' && str_starts_with($path, $directory.'/'))) {
                $rest = substr($path, strlen($directory));

                return $rest === '' || preg_match('#^/[\w./-]+$#', $rest) === 1 ? $name.$rest : $name;
            }
        }
        if (preg_match(self::SYSTEM_PATH, $path) === 1 || preg_match('#^(?:php[\d.]*|(?:storage|bootstrap)/[\w./-]+)$#', $path) === 1) {
            return $path;
        }

        // A program or a file says what it is; a directory can be an account's.
        return preg_match('#/((?:php|mysqldump|mariadb-dump)[\d.]*|[\w-]+\.(?:php|cnf|log|key|ini))$#', $path, $file) === 1 ? '…/'.$file[1] : self::LEFT_OUT;
    }

    /** A file of the site's own code by its place in it, or null for anything else a log may name. */
    public function sourceFile(string $path): ?string
    {
        $prefix = $this->layout->base.'/';
        $file = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : null;

        return $file !== null && preg_match('#^[\w./-]+$#', $file) === 1 && str_ends_with($file, '.php')
            && ! str_contains($file, '..') && ! Str::startsWith($file, 'storage/') && @is_file($path) ? $file : null;
    }
}
