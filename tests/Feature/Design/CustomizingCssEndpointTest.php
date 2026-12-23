<?php

declare(strict_types=1);

namespace Tests\Feature\Design;

use App\Filament\Pages\DesignSettings;
use App\Services\SnsSettingService;
use App\Support\OperatorCss;
use App\Support\SnsSettingKey;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The admin custom CSS document, served as text/css the way OpenPNE 3 did (a <link>ed stylesheet, not
 * an inline <style>): public, dynamic from the DB, with a content ETag for conditional GETs.
 */
class CustomizingCssEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_serves_stored_css_as_text_css(): void
    {
        $this->setSnsSetting(SnsSettingKey::CustomCss, '#logo { color: red; }');

        $response = $this->get('/cache/css/customizing.css');

        $response->assertOk();
        $this->assertSame('#logo { color: red; }', $response->getContent());
        $this->assertStringContainsString('text/css', (string) $response->headers->get('Content-Type'));
        $this->assertNotNull($response->headers->get('ETag'));
        $this->assertStringContainsString('max-age', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_reference_to_another_host_is_emptied_and_the_admin_page_names_it(): void
    {
        $css = 'a{background:url(https://other.example/a.png)}';
        $this->setSnsSetting(SnsSettingKey::CustomCss, $css);

        $this->assertSame('a{background:url(about:invalid)}', $this->get('/cache/css/customizing.css')->getContent());

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
        Livewire::test(DesignSettings::class)
            ->assertSee(__('Not loaded now: :urls', ['urls' => 'https://other.example/a.png']))
            ->assertSchemaStateSet(['customizing_css' => $css]);
    }

    public function test_is_reachable_by_a_guest(): void
    {
        $this->setSnsSetting(SnsSettingKey::CustomCss, 'body{}');

        $this->get('/cache/css/customizing.css')->assertOk();
    }

    public function test_returns_empty_body_when_unset(): void
    {
        $response = $this->get('/cache/css/customizing.css');

        $response->assertOk();
        $this->assertSame('', $response->getContent());
    }

    public function test_the_linked_url_changes_with_the_served_css_and_only_with_it(): void
    {
        $css = 'a{background:url(https://other.example/a.png)}';
        $this->setSnsSetting(SnsSettingKey::CustomCss, $css);
        $filtered = $this->linkedUrl();

        $this->setSnsSetting(SnsSettingKey::SnsName, 'Renamed');
        $this->assertSame($filtered, $this->linkedUrl());

        // Neither setting goes through the settings service, so no cache is cleared.
        config(['openpne.security.operator_raw_html' => true]);
        $raw = $this->linkedUrl();
        config(['openpne.security.operator_raw_html' => false, 'app.url' => 'https://other.example']);
        $this->assertSame($raw, $this->linkedUrl(), 'the same bytes are served');
        $this->assertNotSame($filtered, $raw);

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
        Livewire::test(DesignSettings::class)
            ->fillForm(['customizing_css' => 'a{color:red}'])
            ->call('save')
            ->assertHasNoErrors();
        $this->assertNotContains(classic_custom_css_url(), [$filtered, $raw]);
    }

    public function test_a_classic_page_reads_the_css_only_to_make_its_version(): void
    {
        $this->setSnsSetting(SnsSettingKey::CustomCss, 'a{color:red}');
        $first = $this->linkedUrl();

        // Changed behind the service's back, so a page that read the body again would link another URL.
        DB::table('sns_settings')->where('key', 'customizing_css')->update(['value' => 'a{color:blue}']);

        $this->app->forgetScopedInstances();
        $this->get('/login')->assertOk()->assertSee($first, false);
    }

    public function test_a_page_in_flight_during_a_save_does_not_bring_the_old_version_back(): void
    {
        $this->setSnsSetting(SnsSettingKey::CustomCss, 'a{color:red}');
        $old = OperatorCss::version('a{color:red}');

        $saved = false;
        DB::listen(function (QueryExecuted $query) use (&$saved): void {
            if (! $saved && str_starts_with(strtr($query->sql, '`', '"'), 'select "value"') && $query->bindings === ['customizing_css']) {
                $saved = true;
                app(SnsSettingService::class)->put(SnsSettingKey::CustomCss, 'a{color:blue}');
            }
        });
        $this->get('/login')->assertOk()->assertSee($old, false);

        $this->assertTrue($saved);
        $this->assertStringEndsWith('?v='.OperatorCss::version('a{color:blue}'), $this->linkedUrl());
    }

    /** The custom CSS URL the Classic login page links, checked to answer with the version it names. */
    private function linkedUrl(): string
    {
        // Each page is a request of its own, which starts with nothing memoized.
        $this->app->forgetScopedInstances();

        $this->assertSame(1, preg_match('~href="([^"]*/cache/css/customizing\.css\?v=([^"]+))"~', (string) $this->get('/login')->assertOk()->getContent(), $m));
        $this->assertSame('"'.$m[2].'"', $this->get($m[1])->assertOk()->headers->get('ETag'));

        return $m[1];
    }

    public function test_returns_304_when_the_etag_matches(): void
    {
        $this->setSnsSetting(SnsSettingKey::CustomCss, '#logo { color: red; }');

        $etag = (string) $this->get('/cache/css/customizing.css')->headers->get('ETag');

        $this->get('/cache/css/customizing.css', ['If-None-Match' => $etag])
            ->assertStatus(304);
    }
}
