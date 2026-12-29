<?php

namespace Tests;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Database\StoredTime;
use App\Features\Profile\ProfileVisibilityPolicy;
use App\Files\FileOwners;
use App\Files\ImageCache;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Session\Session;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\CachedState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\WithCachedCommands;
use Illuminate\Foundation\Testing\WithCachedConfig;
use Illuminate\Foundation\Testing\WithCachedEvents;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\Concerns\ActsAsAdmin;
use Tests\Support\MigratedSchema;
use Tests\Support\PassportTestKeys;

abstract class TestCase extends BaseTestCase
{
    use ActsAsAdmin;
    use WithCachedCommands;
    use WithCachedConfig;
    use WithCachedEvents;
    use WithCachedRoutes;

    /** What the cached configuration and routes were built from. */
    private static ?string $cachedFor = null;

    /**
     * Reading the configuration and registering the routes was over half of each test's setup, so a
     * process does both once. A test that changes what they are built from and builds the application
     * again gets them built again, and so does the test after it.
     */
    public function createApplication(): Application
    {
        if ($this->bootInputs() !== self::$cachedFor) {
            $this->forgetCachedConfigAndRoutes();
        }

        $app = parent::createApplication();
        // Read after the boot, which puts .env into the environment.
        self::$cachedFor = $this->bootInputs();
        // Taken here and not in setUp, where ParallelTesting has written this process's names into the
        // configuration of some tests and not of others.
        CachedState::$cachedConfig ??= $app->make('config')->all();
        if (CachedState::$cachedRoutes === null) {
            CachedState::$cachedRoutes = $this->compiledRoutes($app);
            // The first test of a process runs on the kept routes as well, not on the ones they were made from.
            $app->make('router')->setCompiledRoutes(CachedState::$cachedRoutes);
        }

        return $app;
    }

    /** @return array{compiled: array<mixed>, attributes: array<string, array<string, mixed>>} */
    private function compiledRoutes(Application $app): array
    {
        // Compiling names every unnamed route, on the route itself, so it is done on copies and undone in
        // the result. A site that does not cache its routes has null there, and code that cannot take null
        // has to fail here too.
        $routes = new RouteCollection;
        foreach ($app->make('router')->getRoutes()->getRoutes() as $route) {
            $copy = clone $route;
            // As `route:cache` does. A closure is then found again by the line it begins on, and where two begin there the wrong one may be kept.
            $copy->prepareForSerialization();
            $routes->add($copy);
        }
        $compiled = $routes->compile();
        foreach ($compiled['attributes'] as $name => $attributes) {
            if (str_starts_with($name, 'generated::')) {
                unset($compiled['attributes'][$name]['action']['as']);
            }
        }

        return $compiled;
    }

    private function bootInputs(): string
    {
        return hash('xxh128', serialize([$_ENV, $_SERVER, getenv(), Passport::$keyPath]));
    }

    protected function forgetCachedConfigAndRoutes(): void
    {
        CachedState::$cachedConfig = null;
        CachedState::$cachedRoutes = null;
        LoadConfiguration::alwaysUse(null);
        RouteServiceProvider::loadCachedRoutesUsing(null);
    }

    protected function setUp(): void
    {
        // Before the application boots, so the OAuth routes are part of every test's route table.
        PassportTestKeys::ensure();

        parent::setUp();

        $this->withoutVite();

        // A refused login otherwise takes 200 ms, so that its time tells nothing of the account.
        config(['auth.timebox_duration' => 0]);

        // Every raster upload publishes a canonical, so the cache disk is faked for the whole suite.
        Storage::fake('image_cache');

        // Per process and emptied after each test: a draw lock shared with a parallel process would turn a draw into a wait.
        $this->app->when(ImageCache::class)->needs('$lockDirectory')->give($this->imageLockDirectory());

        // Seeded only for RefreshDatabase tests, which own an isolated per-process database; the others
        // share the base database across parallel processes and none depend on the seed.
        if ($this->usesRefreshDatabase() && Schema::hasTable('sns_settings')) {
            $this->setSnsSettings([
                [SnsSettingKey::RegistrationMode, 'open'],
                [SnsSettingKey::CaptchaEnabled, false],
                // A member's stored Open means a web-public page only under this policy; the shipped
                // members-only default is pinned by ProfileVisibilityPolicyTest itself.
                [SnsSettingKey::ProfileVisibilityPolicy, ProfileVisibilityPolicy::MemberChoice],
            ]);
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->imageLockDirectory());
        // A `migrate` that a test gave a --path of its own ends without the migration that puts this back.
        StoredTime::inZone(null);

        parent::tearDown();
    }

    protected function imageLockDirectory(): string
    {
        return sys_get_temp_dir().'/openpne-image-locks-'.getmypid();
    }

    /**
     * A request sent through here starts and ends with an empty memoized cache and no noted file
     * owners, as in production where both live for one request; the test container outlives the
     * request, so the scope is closed by hand.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->forgetMemoizedCaches();
        $this->app->forgetInstance(FileOwners::class);

        try {
            return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        } finally {
            $this->forgetMemoizedCaches();
            $this->app->forgetInstance(FileOwners::class);
        }
    }

    /**
     * Each statement's run count under $run, cache reads aside; eager loads inline their key lists,
     * so those are folded before statements are compared.
     *
     * @return array<string, int>
     */
    protected function applicationQueryCounts(callable $run): array
    {
        $counts = [];
        foreach ($this->applicationQueries($run) as $query) {
            $sql = preg_replace('/ in \([^)]*\)/', ' in (...)', $query['query']);
            $counts[$sql] = ($counts[$sql] ?? 0) + 1;
        }

        return $counts;
    }

    /** The queries a callback runs, leaving out the cache store's and the daily housekeeping tick's. */
    protected function countApplicationQueries(callable $run): int
    {
        return count($this->applicationQueries($run));
    }

    /**
     * The site day's one housekeeping tick (TickHousekeeping) lands on whichever request is first;
     * it is not the page's cost, so its statements are left out with the cache store's, and so is the
     * one question of whether the stored times have moved.
     *
     * @return list<array{query: string, bindings: array<int, mixed>, time: float}>
     */
    private function applicationQueries(callable $run): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $run();

            return array_values(array_filter(
                DB::getQueryLog(),
                fn (array $query): bool => preg_match('/["`]cache(_locks)?["`]/', $query['query']) !== 1
                    && preg_match('/^delete from ["`](registration_tokens|password_help_requests|email_change_requests|second_factor_undos|group_message_sends|mcp_writes|password_reset_tokens)["`] where ["`]created_at["`] < \?$/', $query['query']) !== 1
                    && preg_match('/^delete from ["`]ai_proposals["`]/', $query['query']) !== 1
                    && preg_match('/^delete from ["`]ai_call(s|_destinations)["`]/', $query['query']) !== 1
                    && preg_match('/^delete from ["`]admin_role_invites["`] where ["`]expires_at["`] < \?$/', $query['query']) !== 1
                    && preg_match('/^delete from ["`]reauth_(grants|endings)["`] where ["`]expires_at["`] <= \?$/', $query['query']) !== 1
                    && preg_match('/^delete from ["`]known_browsers["`] where ["`]last_used_at["`] <= \?$/', $query['query']) !== 1
                    && preg_match('/^delete from ["`]oauth_(auth_codes|refresh_tokens|access_tokens)["`] where \(["`]revoked["`] = \? or ["`]expires_at["`] < \?\)/', $query['query']) !== 1
                    && preg_match('/^delete from ["`]oauth_clients["`] where ["`]used_at["`] is null/', $query['query']) !== 1
                    && preg_match('/^select ["`]id["`], ["`]read_at["`], ["`]created_at["`] from ["`]notifications["`] where ["`]id["`] > \?/', $query['query']) !== 1
                    && preg_match('/^update ["`]external_accounts["`] set ["`]refresh_token["`] = \?, ["`]asked_at["`] = \?, ["`]stopped_at["`] = \?/', $query['query']) !== 1
                    // WaitForTimesInUtc asks in every request.
                    && preg_match('/^select exists\(select \* from ["`]migrations["`] where ["`]migration["`] = \?\)/', $query['query']) !== 1,
            ));
        } finally {
            DB::disableQueryLog();
        }
    }

    private function forgetMemoizedCaches(): void
    {
        foreach (array_keys((array) config('cache.stores')) as $store) {
            $this->app->forgetInstance("cache.__memoized:{$store}");
        }
    }

    protected function setUpTraits()
    {
        if ($this->usesRefreshDatabase()) {
            $this->migrateServerOnce();
        }

        return parent::setUpTraits();
    }

    /** MySQL and MariaDB with what the migrations make, run once in a process; a test that ends its transaction has it put back. */
    protected function migrateServerOnce(): void
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true) || RefreshDatabaseState::$migrated) {
            return;
        }

        if (MigratedSchema::kept() === null) {
            $this->artisan('migrate:fresh');
            $this->app[Kernel::class]->setArtisan(null);
            MigratedSchema::keep($connection);
        } else {
            MigratedSchema::kept()->putBack($connection);
        }
        RefreshDatabaseState::$migrated = true;
    }

    /** Whether this test isolates the database per process (and so may safely seed it). */
    private function usesRefreshDatabase(): bool
    {
        return in_array(RefreshDatabase::class, class_uses_recursive(static::class), true);
    }

    /**
     * Called before parent::setUp(), so that a test this database does not run costs no application
     * and no migration. tearDown() still runs, with $this->app null.
     *
     * @param  list<string>  $drivers
     */
    protected function skipBeforeBootUnlessOn(array $drivers, string $reason): void
    {
        // A DB_URL names the driver over DB_CONNECTION, as it does for the connection itself.
        $connection = (new ConfigurationUrlParser)->parseConfiguration([
            'driver' => Env::get('DB_CONNECTION'),
            'url' => Env::get('DB_URL'),
        ]);
        if (! in_array($connection['driver'], $drivers, true)) {
            $this->markTestSkipped($reason);
        }
    }

    /** A read-only directory is only read-only for a non-root user. */
    protected function skipUnlessModeBitsBind(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('mode bits do not bind root');
        }
    }

    /**
     * The test container outlives a request, so between two requests in one test the objects that
     * captured the first request's session store (guards, the built session driver, the redirector)
     * and the scoped bindings must be forgotten by hand. Required when a test crosses the member/admin
     * realm boundary or changes what a scoped service already counted.
     */
    protected function freshRequestState(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance('redirect');
        $this->app->forgetScopedInstances();
    }

    /** The session as the door leaves it for the member: what SessionCredential and ReauthLogin compare on the locked row. */
    protected function sessionHolding(Member $member, ?Session $session = null): Session
    {
        $session ??= $this->app['session.store'];
        $guard = Auth::guard('member');
        if (! $session->has($guard->loginKeyName())) {
            $session->put($guard->loginKeyName(), bin2hex(random_bytes(16)));
            $session->put($guard->signedInAtKey(), now()->getTimestamp());
        }
        $session->put($guard->generationKey(), (int) $member->fresh()?->session_generation);
        $session->put('password_hash_member', $guard->hashPasswordForCookie((string) $member->fresh()?->getAuthPassword()));

        return $session;
    }

    /**
     * For a test that travels past an expiry and asks again: the first signed-in request of a new date
     * runs the daily housekeeping (TickHousekeeping), which prunes what the test still reads. Not for a
     * file session, which compares file times with this clock, up to 12 hours off the wall clock.
     */
    protected function stayWithinTheDay(): void
    {
        $this->travelTo(today()->setTime(12, 0));
    }

    /** Through the guard's login(), which names the login a grant belongs to; actingAs() does not. */
    protected function logInMember(Member $member): static
    {
        Auth::guard('member')->login($member);

        return $this;
    }

    /** A grant as the identity check leaves it, held by a session that login() named. */
    protected function grantFor(Member $member, ReauthPurpose $purpose, ?Session $session = null, ?string $subject = null): string
    {
        $session ??= $this->app['session.store'];
        $guard = Auth::guard('member');
        if (! $session->has($guard->loginKeyName())) {
            $session->put($guard->loginKeyName(), bin2hex(random_bytes(16)));
            $session->put($guard->signedInAtKey(), now()->getTimestamp());
        }
        $grant = ReauthGrants::issue($session, $member->fresh(), $purpose, $subject);
        ReauthGrants::remember($session, $grant);

        return $grant->id;
    }

    /** The framework's login writes it, so a session no request checked before a password change still fails auth.session. */
    protected function assertSessionBindsPassword(Member $member): void
    {
        $this->assertSame(Auth::guard('member')->hashPasswordForCookie((string) $member->fresh()?->getAuthPassword()), session('password_hash_member'));
    }

    /** Render a templated notification mail's plain-text body (the MailMessage delivers text/plain only). */
    protected function renderMailText(MailMessage $mail): string
    {
        return view($mail->view['text'], $mail->viewData)->render();
    }

    /** Persist a global SNS setting for the test and refresh the cached map. */
    protected function setSnsSetting(SnsSettingKey $key, mixed $value): void
    {
        $this->setSnsSettings([[$key, $value]]);
    }

    /** @param  list<array{SnsSettingKey, mixed}>  $settings */
    private function setSnsSettings(array $settings): void
    {
        DB::table('sns_settings')->upsert(
            array_map(static fn (array $setting): array => [
                'key' => $setting[0]->value,
                'value' => $setting[0]->encode($setting[0]->coerce($setting[1])),
            ], $settings),
            ['key'],
            ['value'],
        );
        app(SnsSettingService::class)->clearCache();
        // Scoped services hold the old answer until their scope ends, which the test container never
        // does on its own, so a test comparing counts across two surfaces must not flip a setting
        // between them.
        $this->app->forgetScopedInstances();
    }
}
