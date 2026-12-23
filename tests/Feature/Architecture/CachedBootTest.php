<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Tests\TestCase;

/** TestCase hands every test cached configuration and routes, which have to be what a fresh boot builds. */
class CachedBootTest extends TestCase
{
    private const PROBE = 'OPENPNE_CACHED_BOOT_PROBE';

    protected function tearDown(): void
    {
        unset($_ENV[self::PROBE]);

        parent::tearDown();
    }

    public function test_the_cached_configuration_and_routes_are_those_of_a_fresh_boot(): void
    {
        $this->refreshApplication();
        $this->assertBootWasCached(true);
        $config = $this->configuration();
        $routes = $this->routes();

        $this->forgetCachedConfigAndRoutes();
        $this->refreshApplication();
        $this->assertBootWasCached(false);

        $this->assertNotEmpty($routes);
        $this->assertEquals($this->configuration(), $config);
        $this->assertSame($this->routes(), $routes);
    }

    public function test_a_changed_environment_is_read_by_the_next_boot(): void
    {
        $_ENV[self::PROBE] = '1';
        $this->refreshApplication();

        $this->assertBootWasCached(false);
    }

    private function assertBootWasCached(bool $cached): void
    {
        $this->assertSame($cached, $this->app->configurationIsCached());
        $this->assertSame($cached, $this->app->routesAreCached());
    }

    /** @return array<string, mixed> */
    private function configuration(): array
    {
        // What ParallelTesting sets anew before each test, for the process rather than the boot.
        return Arr::except(config()->all(), [
            'view.compiled',
            'cache.prefix',
            'database.connections.'.config('database.default').'.database',
        ]);
    }

    /** @return list<array<string, mixed>> in the order they are matched */
    private function routes(): array
    {
        return array_map(fn (Route $route): array => [
            'methods' => $route->methods(),
            'domain' => $route->getDomain(),
            'uri' => $route->uri(),
            // Caching gives an unnamed route a generated name.
            'name' => str_starts_with((string) $route->getName(), 'generated::') ? null : $route->getName(),
            'action' => $route->getActionName(),
            'middleware' => $route->gatherMiddleware(),
            'wheres' => $route->wheres,
            'defaults' => $route->defaults,
            'fallback' => $route->isFallback,
        ], array_values($this->app['router']->getRoutes()->getRoutes()));
    }
}
