<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FrameworkErrorPageLanguageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'modern_only');
        // A test request otherwise asks for English.
        $this->withHeader('Accept-Language', 'ja');
    }

    /** @return iterable<string, array{int}> */
    public static function frameworkStatuses(): iterable
    {
        foreach ([401, 402, 403, 404, 419, 429] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[DataProvider('frameworkStatuses')]
    public function test_each_framework_page_declares_the_site_language(int $status): void
    {
        Route::middleware('web')->get("/__error_probe/{$status}", fn () => abort($status));

        $this->get("/__error_probe/{$status}")
            ->assertStatus($status)
            ->assertSee('<html lang="ja">', false);
    }

    /** @return iterable<string, array{int, string}> */
    public static function statusesWithoutAFrameworkPage(): iterable
    {
        yield '405' => [405, '処理できませんでした'];
        yield '409' => [409, '処理できませんでした'];
        yield '413' => [413, '大きすぎて送信できません'];
    }

    #[DataProvider('statusesWithoutAFrameworkPage')]
    public function test_a_status_the_framework_has_no_page_for_speaks_the_site_language(int $status, string $title): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get("/__error_probe/{$status}", fn () => abort($status));

        $this->get("/__error_probe/{$status}")
            ->assertStatus($status)
            ->assertSee('<html lang="ja">', false)
            ->assertSee($title);
    }

    public function test_a_post_to_a_url_nothing_answers_keeps_its_allow_header(): void
    {
        config(['app.debug' => false]);

        $this->post('/no-such-page')
            ->assertStatus(405)
            ->assertHeader('Allow')
            ->assertSee('処理できませんでした');
    }

    public function test_an_error_before_the_session_follows_the_browsers_language(): void
    {
        config(['app.debug' => false]);
        app()->setLocale('ja');

        $this->withHeader('Accept-Language', 'en')->post('/no-such-page')
            ->assertStatus(405)
            ->assertSee('<html lang="en">', false)
            ->assertSee('This request could not be handled');
    }

    public function test_a_body_over_the_php_limit_gets_the_page_ahead_of_the_session(): void
    {
        config(['app.debug' => false]);

        $this->call('POST', '/login', server: ['HTTP_ACCEPT_LANGUAGE' => 'ja', 'CONTENT_LENGTH' => (string) (ini_parse_quantity((string) ini_get('post_max_size')) + 1)])
            ->assertStatus(413)
            ->assertSee('<html lang="ja">', false)
            ->assertSee('大きすぎて送信できません');
    }

    public function test_a_page_at_a_refused_host_name_links_to_the_site(): void
    {
        config(['app.debug' => false, 'app.url' => 'https://sns.example.test']);
        Request::setTrustedHosts(['^sns\\.example\\.test$']);

        try {
            $this->get('http://other.example.test/')
                ->assertStatus(400)
                ->assertSee('処理できませんでした')
                ->assertSee('<a href="https://sns.example.test">', false);
        } finally {
            Request::setTrustedHosts([]);
        }
    }

    public function test_an_unmatched_url_for_a_guest_declares_the_site_language(): void
    {
        $this->get('/no-such-page')
            ->assertNotFound()
            ->assertSee('<html lang="ja">', false)
            ->assertSee('見つかりません');
    }

    public function test_a_member_without_the_role_at_the_admin_panel_gets_the_site_language(): void
    {
        $this->actingAs(Member::factory()->create(), 'member')->get('/admin')
            ->assertForbidden()
            ->assertSee('<html lang="ja">', false);
    }

    public function test_a_guest_whose_browser_asks_for_english_gets_english(): void
    {
        $this->withHeader('Accept-Language', 'en')->get('/no-such-page')
            ->assertNotFound()
            ->assertSee('<html lang="en">', false)
            ->assertSee('Not Found');
    }

    public function test_a_member_who_reads_english_gets_english(): void
    {
        $this->actingAs(Member::factory()->create(['locale' => 'en']), 'member')->get('/no-such-page')
            ->assertNotFound()
            ->assertSee('<html lang="en">', false)
            ->assertSee('Not Found');
    }

    /** Laravel's own copy can change in an update; this fails until the app's copy is made from it again. */
    public function test_the_page_is_the_frameworks_own_but_for_the_language(): void
    {
        $framework = file(base_path('vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/views/minimal.blade.php'));
        $app = file(resource_path('views/errors/minimal.blade.php'));

        $this->assertStringStartsWith('{{--', array_shift($app));
        $this->assertSame("<html lang=\"en\">\n", $framework[1]);
        unset($framework[1], $app[1]);
        $this->assertSame(array_values($framework), array_values($app));
    }
}
