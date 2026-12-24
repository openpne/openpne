<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Member;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/** docs/internals/sessions.md, "An answer that comes after the sign-in". */
class LeftSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
    }

    public function test_an_answer_that_comes_after_the_sign_in_leaves_the_new_session_alone(): void
    {
        [$left, $new] = $this->signIn();

        $late = $this->script($left)->assertOk();

        $late->assertCookieMissing(config('session.cookie'))->assertCookieMissing('XSRF-TOKEN');
        $this->assertDatabaseMissing('sessions', ['id' => $left]);
        $this->request('/member/config', $new)->assertOk();
    }

    public function test_so_does_one_that_had_read_the_old_session_before_the_sign_in(): void
    {
        $left = $this->sessionOf($this->request('/login'));
        Route::middleware('web')->get('/slow-script', function () use ($left): string {
            // The sign-in of another request, as far as the store and the cache show it.
            DB::table('sessions')->where('id', $left)->delete();
            Cache::put('session-left:'.hash('sha256', $left), now()->getTimestamp(), 300);

            return 'slow';
        });

        $late = $this->script($left, '/slow-script')->assertOk();

        $late->assertCookieMissing(config('session.cookie'))->assertCookieMissing('XSRF-TOKEN');
        $this->assertDatabaseMissing('sessions', ['id' => $left]);
    }

    public function test_a_prefetch_is_no_page(): void
    {
        [$left] = $this->signIn();

        $this->withHeader('Sec-Purpose', 'prefetch');
        $this->request('/register', $left)->assertCookieMissing(config('session.cookie'));
    }

    public function test_a_browser_that_never_got_the_new_session_can_sign_in_with_a_passkey_a_little_later(): void
    {
        [$left] = $this->signIn();

        $this->travel(11)->seconds();
        $this->assertSame($left, $this->sessionOf($this->script($left)->assertOk()));
        $this->assertDatabaseHas('sessions', ['id' => $left]);
    }

    public function test_a_page_opened_with_the_old_session_starts_it_again(): void
    {
        [$left] = $this->signIn();

        $this->assertSame($left, $this->sessionOf($this->request('/login', $left)->assertOk()));
    }

    public function test_an_answer_that_took_longer_than_that_is_late_all_the_same(): void
    {
        $left = $this->sessionOf($this->request('/login'));
        Route::middleware('web')->get('/slow-script', function () use ($left): string {
            // Another request signs the member in, and this one goes on for a minute.
            Cache::put('session-left:'.hash('sha256', $left), now()->getTimestamp(), 300);
            $this->travel(60)->seconds();

            return 'slow';
        });

        $this->script($left, '/slow-script')->assertOk()->assertCookieMissing(config('session.cookie'));
    }

    public function test_a_script_whose_session_ran_out_starts_one(): void
    {
        $id = str_repeat('a', 40);

        $this->assertSame($id, $this->sessionOf($this->script($id)->assertOk()));
        $this->assertDatabaseHas('sessions', ['id' => $id]);
    }

    public function test_a_sign_in_goes_through_while_the_cache_does_not_answer(): void
    {
        Event::listen(WritingKey::class, function (WritingKey $event): void {
            if (str_starts_with($event->key, 'session-left:')) {
                throw new RuntimeException('The cache is down.');
            }
        });

        [, $new] = $this->signIn();

        $this->request('/member/config', $new)->assertOk();
    }

    /** @return array{string, string} the session of the login page, and the one the sign-in gave */
    private function signIn(): array
    {
        $member = Member::factory()->create(['password' => 'password']);
        $left = $this->sessionOf($this->request('/login'));
        $new = $this->sessionOf($this->request('/login', $left, ['email' => $member->email, 'password' => 'password'])->assertRedirect());
        $this->assertNotSame($left, $new);

        return [$left, $new];
    }

    /** @param array<string, string>|null $post */
    private function request(string $url, ?string $session = null, ?array $post = null, string $for = 'document'): TestResponse
    {
        $this->freshRequestState();
        $this->defaultCookies = $session === null ? [] : [config('session.cookie') => $session];
        $this->withHeader('Sec-Fetch-Dest', $for);

        $this->withServerVariables(['REQUEST_TIME' => now()->getTimestamp()]);

        return $post === null ? $this->get($url) : $this->post($url, $post);
    }

    private function script(string $session, string $url = '/passkeys/login/options'): TestResponse
    {
        return $this->request($url, $session, for: 'empty');
    }

    private function sessionOf(TestResponse $response): string
    {
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);

        return (string) $cookie->getValue();
    }
}
