<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** docs/internals/sessions.md, "What is flashed for the next page" */
class FlashForNextPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function (): void {
            Route::post('/test/refused', fn () => request()->validate(['name' => 'required']));
            Route::any('/test/background', fn () => 'part');
            Route::get('/test/page', fn () => response((string) session('errors')?->first('name').'|'.session()->getOldInput('note')));
        });
    }

    /** @return array<string, array{array<string, string>}> */
    public static function besideThePage(): array
    {
        return [
            'JSON, with no Fetch Metadata as over plain HTTP' => [['Accept' => 'application/json']],
            'JSON' => [['Accept' => 'application/json', 'Sec-Fetch-Dest' => 'empty']],
            'a fragment' => [['Accept' => 'text/html', 'X-Requested-With' => 'XMLHttpRequest']],
            'a picture' => [['Accept' => 'image/avif,image/*,*/*;q=0.8', 'Sec-Fetch-Dest' => 'image']],
            'a picture, with no Fetch Metadata' => [['Accept' => 'image/avif,image/*,*/*;q=0.8']],
            'a frame' => [['Sec-Fetch-Dest' => 'iframe']],
        ];
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('besideThePage')]
    public function test_the_errors_of_a_refused_form_outlive_a_request_beside_the_page(array $headers): void
    {
        $this->from('/test/page')->post('/test/refused', ['note' => 'typed'])->assertRedirect('/test/page');

        $this->get('/test/background', $headers)->assertOk();
        $this->post('/test/background', [], $headers)->assertOk();

        $this->assertStringEndsWith('|typed', $shown = (string) $this->get('/test/page')->getContent());
        $this->assertNotSame('|typed', $shown);
        $this->assertSame('|', $this->get('/test/page')->getContent());
    }

    /** @return array<string, array{array<string, string>}> */
    public static function pages(): array
    {
        return [
            'a navigation' => [['Sec-Fetch-Dest' => 'document']],
            'a navigation with no Fetch Metadata' => [[]],
            'an Inertia visit' => [['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Sec-Fetch-Dest' => 'empty']],
            'an Inertia visit with no Fetch Metadata' => [['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']],
        ];
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('pages')]
    public function test_a_page_uses_the_flash_up(array $headers): void
    {
        $this->from('/test/page')->post('/test/refused', ['note' => 'typed']);
        if (isset($headers['X-Inertia'])) {
            // Another version is answered with a full load, which keeps the flash for it. Known once a request has run.
            $headers['X-Inertia-Version'] = (string) Inertia::getVersion();
        }

        $this->assertStringEndsWith('|typed', (string) $this->get('/test/page', $headers)->getContent());
        $this->assertSame('|', $this->get('/test/page', $headers)->getContent());
    }

    /** Written back, it could put the errors into the session again after the page had shown them. */
    public function test_a_request_beside_the_page_leaves_the_stored_session_as_it_is(): void
    {
        config(['session.driver' => 'database']);
        $this->app->forgetInstance('session.store');
        $name = config('session.cookie');
        $id = $this->from('/test/page')->post('/test/refused', ['note' => 'typed'])->getCookie($name, false)?->getValue();
        $this->assertSame(1, DB::table('sessions')->count());
        $stored = DB::table('sessions')->value('payload');
        $this->assertStringContainsString('typed', (string) base64_decode((string) $stored));

        $this->withUnencryptedCookie($name, (string) $id)->get('/test/background', ['Accept' => 'application/json', 'Sec-Fetch-Dest' => 'empty'])->assertOk();

        $this->assertSame([$stored], DB::table('sessions')->pluck('payload')->all());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function storingEveryTime(): array
    {
        return [
            'another driver' => [['session.driver' => 'file']],
            'encrypted' => [['session.driver' => 'database', 'session.encrypt' => true]],
        ];
    }

    /** @param  array<string, mixed>  $config */
    #[DataProvider('storingEveryTime')]
    public function test_a_page_that_ran_within_a_request_beside_it_has_used_the_flash_up_for_good(array $config): void
    {
        config([...$config, 'session.files' => $files = sys_get_temp_dir().'/flash-'.bin2hex(random_bytes(6))]);
        mkdir($files);
        $newRequest = function (): void {
            $this->app->forgetInstance('session');
            $this->app->forgetInstance('session.store');
            $this->app->forgetInstance(StartSession::class);
            Facade::clearResolvedInstance('session');
        };
        $name = config('session.cookie');

        try {
            $newRequest();
            $id = (string) $this->from('/test/page')->post('/test/refused', ['note' => 'typed'])->getCookie($name, false)?->getValue();
            $this->withUnencryptedCookie($name, $id);
            $shown = null;
            Route::middleware('web')->get('/test/slow', function () use ($newRequest, &$shown) {
                $outer = request();
                $newRequest();
                $shown = $this->get('/test/page')->getContent();
                $this->app->instance('request', $outer);

                return [];
            });

            $newRequest();
            $this->get('/test/slow', ['Accept' => 'application/json', 'Sec-Fetch-Dest' => 'empty'])->assertOk();

            $this->assertStringEndsWith('|typed', (string) $shown);
            $newRequest();
            $this->assertSame('|', $this->get('/test/page')->getContent());
        } finally {
            File::deleteDirectory($files);
        }
    }

    public function test_a_picture_a_guest_may_not_see_leaves_no_notice_for_the_next_page(): void
    {
        $this->get('/member/config', ['Sec-Fetch-Dest' => 'image'])->assertRedirect(route('login'))->assertSessionMissing('status');
        $this->get('/member/config', ['Sec-Fetch-Dest' => 'document'])->assertRedirect(route('login'))->assertSessionHas('status');
    }
}
