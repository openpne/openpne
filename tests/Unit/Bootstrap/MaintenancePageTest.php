<?php

declare(strict_types=1);

namespace Tests\Unit\Bootstrap;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** The page `php artisan down --render` leaves for public/index.php to send without booting the framework. */
class MaintenancePageTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir().'/openpne-maintenance-'.bin2hex(random_bytes(6));
        mkdir($this->storage.'/framework', 0700, true);
        copy(
            __DIR__.'/../../../vendor/laravel/framework/src/Illuminate/Foundation/Console/stubs/maintenance-mode.stub',
            $this->storage.'/framework/maintenance.php',
        );
        file_put_contents($this->storage.'/framework/down', json_encode(['status' => 503, 'template' => 'closed for a while']));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->storage.'/framework/*') ?: []);
        rmdir($this->storage.'/framework');
        rmdir($this->storage);
    }

    /** A browser going back would otherwise show it as the page long after the site is up. */
    public function test_no_browser_keeps_it(): void
    {
        // A real server, since the CLI keeps no headers to read.
        $server = new Process([PHP_BINARY, '-S', '127.0.0.1:0', __DIR__.'/../../../public/index.php'], null, ['LARAVEL_STORAGE_PATH' => $this->storage]);
        $server->start();

        try {
            $server->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'started'));
            $this->assertSame(1, preg_match('#http://127\.0\.0\.1:\d+#', $server->getErrorOutput(), $address));

            $body = file_get_contents($address[0].'/', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
            $headers = http_get_last_response_headers() ?? [];
        } finally {
            $server->stop(0);
        }

        $this->assertSame('closed for a while', $body);
        $this->assertStringContainsString(' 503 ', $headers[0]);
        $this->assertContains('Cache-Control: no-store', $headers);
    }
}
