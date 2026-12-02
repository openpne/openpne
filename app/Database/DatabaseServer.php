<?php

declare(strict_types=1);

namespace App\Database;

use Illuminate\Support\Str;

final readonly class DatabaseServer
{
    public const MYSQL_MINIMUM = '8.0.17';

    public const MARIADB_MINIMUM = '10.11';

    private function __construct(
        public bool $mariaDb,
        public string $version,
    ) {}

    public static function fromVersion(string $version): self
    {
        return new self(str_contains($version, 'MariaDB'), Str::before($version, '-'));
    }

    public function supported(): bool
    {
        return version_compare($this->version, $this->mariaDb ? self::MARIADB_MINIMUM : self::MYSQL_MINIMUM, '>=');
    }

    /** The first version of this server's kind that OpenPNE runs on, named as name() names a server. */
    public function minimum(): string
    {
        return $this->mariaDb ? 'MariaDB '.self::MARIADB_MINIMUM : 'MySQL '.self::MYSQL_MINIMUM;
    }

    /** @return array{mysql_minimum: string, mariadb_minimum: string} */
    public static function minimums(): array
    {
        return ['mysql_minimum' => self::MYSQL_MINIMUM, 'mariadb_minimum' => self::MARIADB_MINIMUM];
    }

    /** The connection driver this server takes; the other one's collations or branches do not fit it. */
    public function driver(): string
    {
        return $this->mariaDb ? 'mariadb' : 'mysql';
    }

    public function name(): string
    {
        return ($this->mariaDb ? 'MariaDB ' : 'MySQL ').$this->version;
    }
}
