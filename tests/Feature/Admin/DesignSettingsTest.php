<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Middleware\SetLocale;
use App\Services\SnsSettingService;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DesignSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/design-settings';

    private const SCRIPT = '<script>alert(1)</script>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        DB::table('sns_settings')->truncate();
        app(SnsSettingService::class)->clearCache();
        $this->actingAsAdmin();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_it_edits_the_css_and_the_texts_of_the_mode_in_force(bool $raw): void
    {
        config(['openpne.security.operator_raw_html' => $raw]);

        $expected = array_filter(
            SnsSettingKey::inGroup(SettingGroup::Design),
            static fn (SnsSettingKey $key): bool => $key === SnsSettingKey::CustomCss || $key->isOperatorMarkdown() !== $raw,
        );

        $this->assertEqualsCanonicalizing(array_column($expected, 'value'), array_keys($this->values()));
        $this->assertSame($raw ? [null, 'HTML insertion', 'Footer'] : [null, 'Page inserts', 'Footer'], array_column($this->props()['sections'], 'title'));
    }

    /** A stylesheet's @charset has to be its first byte. */
    public function test_a_stylesheet_is_stored_as_written_and_reaches_the_site(): void
    {
        $css = "\n@charset \"UTF-8\";\nbody { margin: 0; }\n";

        $this->put(self::URL, ['customizing_css' => $css])->assertSessionHasNoErrors();

        $this->assertSame($css, DB::table('sns_settings')->where('key', 'customizing_css')->value('value'));
        $this->assertSame($css, app(SnsSettingService::class)->get(SnsSettingKey::CustomCss));
        $this->put(self::URL, ['customizing_css' => str_repeat('a', 65536)])->assertSessionHasErrors('customizing_css');
    }

    /** The page shows a text nobody stored as blank, or as its default; what it was converted to since is kept. */
    public function test_a_save_stores_only_what_was_changed_on_the_page(): void
    {
        $this->setSnsSetting(SnsSettingKey::PcHtmlTop, '<b>insert</b>');
        $this->setSnsSetting(SnsSettingKey::FooterAfter, '<b>footer</b>');
        $this->artisan('openpne:convert-operator-html')->assertSuccessful();

        $this->put(self::URL, ['insert_bottom_markdown' => 'new', 'footer_before_markdown' => ''])->assertSessionHasNoErrors();

        $this->assertSame([
            'footer_after_markdown' => '**footer**',
            'footer_before_markdown' => '',
            'insert_bottom_markdown' => 'new',
            'insert_top_markdown' => '**insert**',
        ], DB::table('sns_settings')->where('key', 'like', '%_markdown')->orderBy('key')->pluck('value', 'key')->all());
        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after', 'value' => '<b>footer</b>']);
    }

    public function test_the_texts_of_the_other_mode_are_never_written(): void
    {
        $this->setSnsSetting(SnsSettingKey::PcHtmlHead, self::SCRIPT);
        $this->put(self::URL, ['pc_html_head' => 'tampered', 'customizing_css' => 'a{}'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sns_settings', ['key' => 'pc_html_head', 'value' => self::SCRIPT]);

        config(['openpne.security.operator_raw_html' => true]);
        $this->put(self::URL, ['footer_after_markdown' => 'tampered', 'footer_after' => '<b>x</b>'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sns_settings', ['key' => 'footer_after_markdown']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after', 'value' => '<b>x</b>']);
    }

    /** A default that was never stored is no previous content. */
    public function test_the_html_the_site_no_longer_shows_is_shown_read_only(): void
    {
        $this->assertSame([], $this->props()['previousHtml']);

        $this->setSnsSetting(SnsSettingKey::PcHtmlHead, self::SCRIPT);
        $this->setSnsSetting(SnsSettingKey::PcHtmlTop, '');
        $this->assertSame([['label' => SnsSettingKey::PcHtmlHead->label(), 'html' => self::SCRIPT]], $this->props()['previousHtml']);

        config(['openpne.security.operator_raw_html' => true]);
        $this->assertSame([], $this->props()['previousHtml']);
    }

    public function test_the_note_names_the_modern_screen_only_where_it_opens(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicDefault->value);
        $this->assertStringNotContainsString('HTML insertion settings', $this->props()['note']);
        $this->assertSame([], $this->props()['links']);

        config(['openpne.security.operator_raw_html' => true]);
        $this->assertStringContainsString('HTML insertion settings', $this->props()['note']);
        $this->assertCount(1, $this->props()['links']);

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly->value);
        $this->assertNull($this->props()['note']);
    }

    /** @return array<string, mixed> */
    private function props(): array
    {
        $props = [];
        $this->withSession([SetLocale::ADMIN_SESSION_KEY => 'en'])->get(self::URL)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->component('design-settings', false)->toArray()['props'];
        });

        return $props;
    }

    /** @return array<string, string> */
    private function values(): array
    {
        return array_column(array_merge(...array_column($this->props()['sections'], 'fields')), 'value', 'name');
    }
}
