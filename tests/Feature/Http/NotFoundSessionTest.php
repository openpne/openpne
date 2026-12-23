<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Http\Middleware\PreventRequestForgery;
use App\Models\Gadget;
use App\Models\Member;
use App\Services\GadgetService;
use App\Support\SnsSettingKey;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** docs/internals/sessions.md, "A 404 for a new visitor". */
class NotFoundSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('surfaces')]
    public function test_a_missing_page_leaves_a_new_visitor_no_session(string $surface, array $config = []): void
    {
        config($config);
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, $surface);
        $this->languageBox();

        $response = $this->get('/wp-login.php')->assertNotFound();

        $this->assertSame([], $response->headers->getCookies());
        $this->assertDatabaseCount('sessions', 0);
        $this->assertSame($surface !== 'modern_only', str_contains((string) $response->getContent(), 'data-language-switch'));
    }

    /** @return array<string, array{0: string, 1?: array<string, mixed>}> */
    public static function surfaces(): array
    {
        return [
            'modern' => ['modern_only'],
            'classic' => ['classic_default'],
            'cookies on a sub-path' => ['classic_default', ['session.path' => '/sns', 'session.domain' => '.example.test']],
            'cookies on an empty path' => ['classic_default', ['session.path' => '', 'session.domain' => '']],
        ];
    }

    public function test_a_page_that_exists_still_starts_a_session(): void
    {
        $this->get('/login')->assertOk()->assertCookie(config('session.cookie'));

        $this->assertDatabaseCount('sessions', 1);
    }

    public function test_a_visitor_with_the_cookie_keeps_the_session(): void
    {
        $id = $this->get('/login')->getCookie(config('session.cookie'))->getValue();
        $this->freshRequestState();
        DB::table('sessions')->update(['last_activity' => now()->subHour()->getTimestamp()]);

        $this->withCookie(config('session.cookie'), $id)->get('/wp-login.php')
            ->assertNotFound()
            ->assertCookie(config('session.cookie'), $id)
            ->assertCookie(PreventRequestForgery::cookieName());

        $this->assertGreaterThan(now()->subMinute()->getTimestamp(), (int) DB::table('sessions')->where('id', $id)->value('last_activity'));
    }

    public function test_a_member_keeps_the_session(): void
    {
        $this->actingAs(Member::factory()->create())->get('/wp-login.php')
            ->assertNotFound()
            ->assertCookie(config('session.cookie'));
    }

    public function test_what_the_request_stored_or_a_form_on_the_page_keeps_the_session(): void
    {
        Route::middleware('web')->get('/__stores', function (): never {
            session()->put('kept', 'yes');
            abort(404);
        });
        Route::middleware('web')->get('/__form', fn () => response('<form method="post">'.csrf_field().'</form>', 404));

        $this->get('/__stores')->assertNotFound()->assertCookie(config('session.cookie'));
        $this->freshRequestState();
        $this->get('/__form')->assertNotFound()->assertCookie(config('session.cookie'));

        $this->assertDatabaseCount('sessions', 2);
    }

    public function test_the_language_box_of_a_missing_page_works_without_a_session(): void
    {
        $this->checkForgery();
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'classic_default');
        $this->languageBox();
        $page = url('/no-such-page');
        preg_match('/name="_token" value="([^"]+)"/', (string) $this->get($page)->getContent(), $token);
        $form = ['_token' => $token[1], 'locale' => 'en', 'return' => $page];

        foreach ([
            ['Origin' => 'https://evil.example'],
            ['Origin' => 'http://localhost:8080'],
            ['Origin' => 'null'],
            ['Origin' => ''],
            ['Origin' => 'http://localhost', 'Sec-Fetch-Site' => 'same-site'],
        ] as $headers) {
            $this->freshRequestState();
            $this->post('/locale', $form, $headers)->assertStatus(419);
        }

        $this->freshRequestState();
        $switched = $this->post('/locale', $form, ['Origin' => 'http://localhost'])->assertRedirect($page);

        $this->freshRequestState();
        $this->withCookie(config('session.cookie'), $switched->getCookie(config('session.cookie'))->getValue())
            ->get($page, ['Accept-Language' => 'ja'])
            ->assertNotFound()
            ->assertSee('<html lang="en">', false);
    }

    public function test_the_language_box_of_a_missing_page_that_hides_its_origin_keeps_the_session(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'classic_default');
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->languageBox();

        $this->get('/register')
            ->assertNotFound()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('data-language-switch', false)
            ->assertCookie(config('session.cookie'));
        $this->assertDatabaseCount('sessions', 1);
    }

    public function test_the_origin_opens_no_other_form(): void
    {
        $this->checkForgery();

        $this->post('/login', ['email' => 'a@example.com', 'password' => 'x'], ['Origin' => 'http://localhost'])->assertStatus(419);
    }

    private function languageBox(): void
    {
        Gadget::create(['context' => 'sidebanner', 'zone' => 'contents', 'name' => 'languageSelecterBox', 'sort_order' => 0]);
        app(GadgetService::class)->clearCache();
    }

    private function checkForgery(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (Application $app) => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    }
}
