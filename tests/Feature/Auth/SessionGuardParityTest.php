<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\SessionGuard;
use App\Models\Member;
use Illuminate\Auth\SessionGuard as FrameworkSessionGuard;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The app's `user()` is the framework's own with the revocation check added, so on a member that is
 * neither revoked nor banned the two must agree; a change upstream shows here.
 */
class SessionGuardParityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function sessions(): array
    {
        return ['signed in' => ['signed in'], 'signed out' => ['signed out'], 'member gone' => ['member gone']];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{mixed, list<string>, array<string, mixed>}
     */
    private function read(bool $framework, array $attributes): array
    {
        $session = new Store('parity', new ArraySessionHandler(120));
        $session->put($attributes);
        $fired = [];
        $events = new Dispatcher($this->app);
        $events->listen('*', function (string $event) use (&$fired): void {
            $fired[] = $event;
        });

        $this->app->instance('session.store', $session);
        $guard = $framework
            ? new FrameworkSessionGuard('member', $this->app['auth']->createUserProvider(config('auth.guards.member.provider')), $session, $this->app['request'])
            : SessionGuard::make($this->app, 'member', config('auth.guards.member'));
        $guard->setDispatcher($events);
        $guard->setCookieJar($this->app['cookie']);

        return [$guard->user()?->getAuthIdentifier(), $fired, $session->all()];
    }

    #[DataProvider('sessions')]
    public function test_the_guard_reads_the_session_as_the_framework_does(string $case): void
    {
        $member = Member::factory()->create();
        $name = SessionGuard::make($this->app, 'member', config('auth.guards.member'))->getName();
        $attributes = match ($case) {
            'signed in' => [$name => $member->getKey(), $name.'_at' => now()->getTimestamp(), $name.'_generation' => 0],
            'signed out' => [],
            'member gone' => [$name => 999999, $name.'_at' => now()->getTimestamp(), $name.'_generation' => 0],
        };

        $this->assertSame($this->read(true, $attributes), $this->read(false, $attributes));
        $this->assertSame($case === 'signed in' ? $member->getKey() : null, $this->read(false, $attributes)[0]);
    }
}
