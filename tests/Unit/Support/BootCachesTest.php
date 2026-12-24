<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\BootCaches;
use Closure;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/** On a site of its own: the caches of the running application are not touched. */
class BootCachesTest extends TestCase
{
    private const CACHES = ['config.php', 'routes-v7.php', 'events.php', 'filament/panels/admin.php'];

    private string $base;

    private Application $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/openpne-boot-'.bin2hex(random_bytes(6));
        foreach (['bootstrap/cache/filament/panels', 'app/Filament/Pages', 'app/Providers', 'config', 'routes', 'app/Listeners/Friend', 'vendor/composer'] as $directory) {
            mkdir("{$this->base}/{$directory}", recursive: true);
        }
        foreach (['.env' => 'APP_NAME=a', 'config/app.php' => '<?php', 'routes/web.php' => '<?php', 'app/Providers/AppServiceProvider.php' => '<?php', 'app/Listeners/Friend/Notify.php' => '<?php'] as $file => $content) {
            file_put_contents("{$this->base}/{$file}", $content);
        }

        $running = Container::getInstance();
        $this->site = new Application($this->base);
        Container::setInstance($running);
        Facade::setFacadeApplication($running);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_caches_stay_while_nothing_has_changed(): void
    {
        $this->optimize();

        BootCaches::dropStale($this->site);

        $this->assertSame(self::CACHES, $this->caches());
    }

    /** @param Closure(string): mixed $change */
    #[DataProvider('changes')]
    public function test_a_change_drops_them(Closure $change): void
    {
        $this->optimize();

        $change($this->base);
        clearstatcache();
        BootCaches::dropStale($this->site);

        $this->assertSame([], $this->caches());
        $this->assertFileDoesNotExist("{$this->base}/bootstrap/cache/openpne-stamp");
    }

    /** @return array<string, array{Closure(string): mixed}> */
    public static function changes(): array
    {
        return [
            'an edit of .env' => [fn (string $base) => file_put_contents("{$base}/.env", 'APP_NAME=b')],
            'an older .env put back' => [fn (string $base) => file_put_contents("{$base}/.env", 'APP_NAME=0') && touch("{$base}/.env", 1)],
            'an environment file of its own' => [fn (string $base) => file_put_contents("{$base}/.env.production", 'APP_NAME=b')],
            'a provider' => [fn (string $base) => touch("{$base}/app/Providers/AppServiceProvider.php", 1)],
            'a route' => [fn (string $base) => file_put_contents("{$base}/routes/web.php", '<?php // more')],
            'a setting file' => [fn (string $base) => touch("{$base}/config/app.php", 1)],
            'a screen of the admin panel gone' => [fn (string $base) => touch("{$base}/app/Filament/Pages", 1)],
            'the keys of OAuth' => [fn (string $base) => mkdir("{$base}/storage") && touch("{$base}/storage/oauth-private.key")],
            'a new listener' => [fn (string $base) => file_put_contents("{$base}/app/Listeners/Friend/Another.php", '<?php')],
        ];
    }

    /** Left out of the release on purpose, or being saved: the caches are all the site has. */
    public function test_without_an_env_to_read_they_stay(): void
    {
        $this->optimize();

        file_put_contents("{$this->base}/.env", '');
        BootCaches::dropStale($this->site);
        unlink("{$this->base}/.env");
        BootCaches::dropStale($this->site);

        $this->assertSame(self::CACHES, $this->caches());
    }

    public function test_a_command_killed_half_way_leaves_them_watched(): void
    {
        BootCaches::listen($events = new Dispatcher, $this->site);
        $events->dispatch(new CommandStarting('optimize', new ArrayInput([]), new NullOutput));
        file_put_contents("{$this->base}/bootstrap/cache/config.php", '<?php return [];');

        file_put_contents("{$this->base}/.env", 'APP_NAME=b');
        BootCaches::dropStale($this->site);

        $this->assertSame([], $this->caches());
    }

    public function test_a_change_made_while_the_command_ran_is_not_missed(): void
    {
        $this->optimize(fn () => file_put_contents("{$this->base}/.env", 'APP_NAME=b'));

        BootCaches::dropStale($this->site);

        $this->assertSame([], $this->caches());
    }

    /** Another request comes while the command is still writing. */
    public function test_caches_being_made_are_left_alone(): void
    {
        $this->optimize();
        file_put_contents("{$this->base}/.env", 'APP_NAME=b');

        $this->optimize(function (): void {
            BootCaches::dropStale($this->site);
            $this->assertSame(self::CACHES, $this->caches());
        });

        BootCaches::dropStale($this->site);
        $this->assertSame(self::CACHES, $this->caches());
    }

    public function test_a_command_that_makes_none_leaves_no_mark(): void
    {
        $this->during('migrate', fn () => null);

        $this->assertFileDoesNotExist("{$this->base}/bootstrap/cache/openpne-stamp");
    }

    private function optimize(?Closure $meanwhile = null): void
    {
        $this->during('optimize', function () use ($meanwhile): void {
            foreach (self::CACHES as $file) {
                file_put_contents("{$this->base}/bootstrap/cache/{$file}", '<?php return [];');
            }
            $meanwhile?->__invoke();
        });
    }

    private function during(string $command, Closure $work): void
    {
        $events = new Dispatcher;
        BootCaches::listen($events, $this->site);

        $events->dispatch(new CommandStarting($command, new ArrayInput([]), new NullOutput));
        $work();
        $events->dispatch(new CommandFinished($command, new ArrayInput([]), new NullOutput, 0));
    }

    /** @return list<string> */
    private function caches(): array
    {
        return array_values(array_filter(self::CACHES, fn (string $file): bool => is_file("{$this->base}/bootstrap/cache/{$file}")));
    }
}
