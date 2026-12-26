<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Files\ImageFastPath;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Models\ReauthGrant;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Each browser is a cookie jar sent through the real session middleware. A stale write-back is a
 * session payload copied before an ending and put back after it, as a request in flight would.
 */
class ReauthLoginDriverTest extends TestCase
{
    use RefreshDatabase;

    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->scratch = storage_path('framework/testing/reauth-login-'.getmypid());
        File::ensureDirectoryExists($this->scratch);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['database' => ['database'], 'file' => ['file']];
    }

    private function useDriver(string $driver): void
    {
        config(['session.driver' => $driver, 'session.files' => $this->scratch]);
        $this->freshRequestState();
    }

    /**
     * @param  array<string, string>  $jar
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    private function send(array &$jar, string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        $this->freshRequestState();
        $this->app->forgetInstance('auth.driver');
        $plain = [ImageFastPath::COOKIE, ImageFastPath::SECURE_COOKIE];
        $cookies = [];
        foreach ($jar as $name => $value) {
            $cookies[$name] = in_array($name, $plain, true)
                ? $value
                : encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()).$value, false);
        }

        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $response = $this->call($method, $uri, $data, $cookies, [], $server);

        foreach ($response->headers->getCookies() as $cookie) {
            $name = $cookie->getName();
            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < now()->getTimestamp()) {
                unset($jar[$name]);

                continue;
            }
            $jar[$name] = in_array($name, $plain, true) ? (string) $cookie->getValue() : (string) $response->getCookie($name)->getValue();
        }

        return $response;
    }

    /** @return array<string, string> */
    private function browserSignedIn(Member $member): array
    {
        $jar = [];
        $this->send($jar, 'GET', '/login');
        $this->send($jar, 'POST', '/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect();

        return $jar;
    }

    /** @param  array<string, string>  $jar */
    private function check(array &$jar): TestResponse
    {
        return $this->send($jar, 'POST', '/member/reauth/email-change', ['current_password' => 'password'], ['Accept' => 'application/json']);
    }

    /** @param  array<string, string>  $jar */
    private function save(array &$jar, string $grant): TestResponse
    {
        return $this->send($jar, 'POST', '/member/config/email', ['reauth_grant' => $grant, 'new_email' => 'new@example.com']);
    }

    /** @param  array<string, string>  $jar */
    private function sessionId(array $jar): string
    {
        return $jar[(string) config('session.cookie')];
    }

    private function payload(string $driver, string $id): string
    {
        return $driver === 'file'
            ? File::get($this->scratch.'/'.$id)
            : (string) DB::table('sessions')->where('id', $id)->value('payload');
    }

    private function writeBack(string $driver, string $id, string $payload): void
    {
        if ($driver === 'file') {
            File::put($this->scratch.'/'.$id, $payload);

            return;
        }
        DB::table('sessions')->updateOrInsert(['id' => $id], ['payload' => $payload, 'last_activity' => now()->getTimestamp()]);
    }

    #[DataProvider('drivers')]
    public function test_a_grant_from_before_a_logout_is_refused_on_a_session_written_back_after_it(string $driver): void
    {
        $this->useDriver($driver);
        $jar = $this->browserSignedIn(Member::factory()->create());
        $grant = (string) $this->check($jar)->assertCreated()->json('grant');
        $stale = $jar;
        $payload = $this->payload($driver, $this->sessionId($jar));

        $this->send($jar, 'POST', '/logout')->assertRedirect();
        $this->writeBack($driver, $this->sessionId($stale), $payload);

        $this->save($stale, $grant)->assertRedirect(route('member.reauth.show', ['purpose' => 'email-change']));
        $this->assertSame(0, EmailChangeRequest::count());
        $this->assertNotNull(ReauthGrant::find($grant)?->revoked_at);
    }

    #[DataProvider('drivers')]
    public function test_no_grant_is_issued_on_a_session_written_back_after_its_logout(string $driver): void
    {
        $this->useDriver($driver);
        $jar = $this->browserSignedIn(Member::factory()->create());
        $stale = $jar;
        $payload = $this->payload($driver, $this->sessionId($jar));

        $this->send($jar, 'POST', '/logout')->assertRedirect();
        $this->writeBack($driver, $this->sessionId($stale), $payload);

        $this->check($stale)->assertUnauthorized()->assertJsonPath('reason', 'relogin');
        $this->assertSame(0, ReauthGrant::count());
    }

    #[DataProvider('drivers')]
    public function test_of_two_checks_only_the_last_grant_is_spent_whichever_answer_lands_last(string $driver): void
    {
        $this->useDriver($driver);
        $jar = $this->browserSignedIn(Member::factory()->create());
        $first = (string) $this->check($jar)->assertCreated()->json('grant');
        $slow = $this->payload($driver, $this->sessionId($jar));
        $second = (string) $this->check($jar)->assertCreated()->json('grant');

        $this->writeBack($driver, $this->sessionId($jar), $slow);
        $this->save($jar, $first)->assertRedirect(route('member.reauth.show', ['purpose' => 'email-change']));
        $this->save($jar, $second)->assertRedirect(route('member.reauth.show', ['purpose' => 'email-change']));

        $this->assertSame(0, EmailChangeRequest::count());
        $this->assertNotNull(ReauthGrant::find($first)?->revoked_at);
    }

    #[DataProvider('drivers')]
    public function test_a_new_login_after_a_logout_neither_needs_a_relogin_nor_spends_the_old_grant(string $driver): void
    {
        $this->useDriver($driver);
        $member = Member::factory()->create();
        $jar = $this->browserSignedIn($member);
        $old = (string) $this->check($jar)->assertCreated()->json('grant');
        $this->send($jar, 'POST', '/logout')->assertRedirect();

        $jar = $this->browserSignedIn($member);
        $this->save($jar, $old)->assertRedirect(route('member.reauth.show', ['purpose' => 'email-change']));
        $grant = (string) $this->check($jar)->assertCreated()->json('grant');
        $this->save($jar, $grant)->assertRedirect(route('member.config', ['category' => 'email']));

        $this->assertSame(1, EmailChangeRequest::count());
    }
}
