<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Database\DatabaseServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseServerTest extends TestCase
{
    /** @return array<string, array{string, string, bool}> */
    public static function versions(): array
    {
        // VERSION() on the official images and distribution packages.
        return [
            'MySQL 5.7' => ['5.7.44', 'MySQL 5.7.44', false],
            'MySQL 5.7 on a distribution' => ['5.7.44-log', 'MySQL 5.7.44', false],
            'MySQL 8.0.16' => ['8.0.16', 'MySQL 8.0.16', false],
            'MySQL 8.0 on Ubuntu' => ['8.0.44-0ubuntu0.24.04.1', 'MySQL 8.0.44', true],
            'MySQL 8.0.17' => ['8.0.17', 'MySQL 8.0.17', true],
            'MySQL 8.4' => ['8.4.13', 'MySQL 8.4.13', true],
            'MariaDB 10.6' => ['10.6.28-MariaDB-ubu2204', 'MariaDB 10.6.28', false],
            'MariaDB 10.10' => ['10.10.7-MariaDB', 'MariaDB 10.10.7', false],
            'MariaDB 10.11.0' => ['10.11.0-MariaDB', 'MariaDB 10.11.0', true],
            'MariaDB 10.11' => ['10.11.19-MariaDB-ubu2204', 'MariaDB 10.11.19', true],
            'MariaDB 11.4' => ['11.4.13-MariaDB-ubu2404', 'MariaDB 11.4.13', true],
            'MariaDB 11.8' => ['11.8.9-MariaDB-ubu2404', 'MariaDB 11.8.9', true],
        ];
    }

    #[DataProvider('versions')]
    public function test_the_version_names_the_server_and_whether_openpne_runs_on_it(string $version, string $name, bool $supported): void
    {
        $server = DatabaseServer::fromVersion($version);

        $this->assertSame([$name, $supported], [$server->name(), $server->supported()]);
    }
}
