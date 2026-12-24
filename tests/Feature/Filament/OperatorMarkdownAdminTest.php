<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\BannerSettings;
use App\Filament\Pages\DesignSettings;
use App\Models\Banner;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OperatorMarkdownAdminTest extends TestCase
{
    use RefreshDatabase;

    private const SCRIPT = '<script>alert(1)</script>';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('sns_settings')->truncate();
        app(SnsSettingService::class)->clearCache();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_the_design_page_edits_the_markdown_keys_and_not_the_html_ones(): void
    {
        $page = Livewire::test(DesignSettings::class);

        foreach (SnsSettingKey::cases() as $key) {
            if ($key->isOperatorMarkdown() || $key === SnsSettingKey::CustomCss) {
                $page->assertFormFieldExists($key->value);
            } elseif ($key->markdownCounterpart() !== null || $key === SnsSettingKey::PcHtmlHead) {
                $page->assertFormFieldDoesNotExist($key->value);
            }
        }

        $page->assertSee(__('Page inserts'))->assertDontSee(__('HTML insertion'))->assertDontSee(__('Previous HTML'));
    }

    public function test_saving_the_design_page_writes_the_markdown_and_leaves_the_html_rows(): void
    {
        $this->setSnsSetting(SnsSettingKey::PcHtmlTop, '<b>old</b>');
        $this->setSnsSetting(SnsSettingKey::PcHtmlHead, self::SCRIPT);

        Livewire::test(DesignSettings::class)
            ->fillForm(['insert_top_markdown' => '**new**', 'footer_after_markdown' => ''])
            ->set('data.previous_pc_html_top', 'tampered')
            ->set('data.pc_html_head', 'tampered')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_top_markdown', 'value' => '**new**']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after_markdown', 'value' => '']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'pc_html_top', 'value' => '<b>old</b>']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'pc_html_head', 'value' => self::SCRIPT]);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'footer_after']);
    }

    public function test_the_design_page_shows_stored_html_read_only_and_escaped(): void
    {
        $this->setSnsSetting(SnsSettingKey::PcHtmlHead, self::SCRIPT);
        $this->setSnsSetting(SnsSettingKey::PcHtmlTop, '');

        Livewire::test(DesignSettings::class)
            ->assertSee(__('Previous HTML'))
            ->assertFormFieldExists('previous_pc_html_head')
            ->assertFormFieldDisabled('previous_pc_html_head')
            ->assertFormFieldDoesNotExist('previous_pc_html_top')
            ->assertFormFieldDoesNotExist('previous_footer_after')
            ->assertSchemaStateSet(['previous_pc_html_head' => self::SCRIPT])
            ->assertDontSee(self::SCRIPT, false);
    }

    public function test_the_banner_page_saves_markdown_and_leaves_the_html(): void
    {
        Banner::create(['name' => 'top_after', 'is_use_html' => true, 'html' => self::SCRIPT, 'markdown' => 'old']);

        Livewire::test(BannerSettings::class)
            ->assertSee(__('Use custom text'))
            ->assertDontSee(__('Use custom HTML'))
            ->assertFormFieldDisabled('top_after_html')
            ->assertDontSee(self::SCRIPT, false)
            ->fillForm(['top_after_markdown' => '**new**'])
            ->set('data.top_after_html', 'tampered')
            ->call('save')
            ->assertHasNoErrors();

        $banner = Banner::where('name', 'top_after')->firstOrFail();
        $this->assertSame('**new**', $banner->markdown);
        $this->assertSame(self::SCRIPT, $banner->html);
    }

    public function test_an_emptied_banner_text_is_stored_as_empty_not_null(): void
    {
        Banner::create(['name' => 'top_after', 'is_use_html' => true, 'html' => '<b>old</b>', 'markdown' => 'old']);

        Livewire::test(BannerSettings::class)
            ->fillForm(['top_after_markdown' => ''])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('', Banner::where('name', 'top_after')->value('markdown'));
    }

    /** A save before the conversion must not mark the untouched values as converted. */
    public function test_saving_leaves_values_nobody_wrote_unconverted(): void
    {
        $this->setSnsSetting(SnsSettingKey::FooterAfter, '<b>old</b>');
        Banner::create(['name' => 'top_after', 'is_use_html' => true, 'html' => '<b>old</b>']);
        Banner::create(['name' => 'top_before', 'is_use_html' => true, 'html' => '<b>old</b>']);

        Livewire::test(DesignSettings::class)->fillForm(['insert_top_markdown' => 'new'])->call('save')->assertHasNoErrors();
        Livewire::test(BannerSettings::class)->fillForm(['top_before_markdown' => 'new'])->call('save')->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_top_markdown', 'value' => 'new']);
        $this->assertSame(1, DB::table('sns_settings')->where('key', 'like', '%_markdown')->count());
        $this->assertSame('new', Banner::where('name', 'top_before')->value('markdown'));
        $this->assertNull(Banner::where('name', 'top_after')->value('markdown'));
    }

    public function test_a_save_keeps_what_the_conversion_wrote_after_the_form_was_opened(): void
    {
        $this->setSnsSetting(SnsSettingKey::PcHtmlTop, '<b>insert</b>');
        $this->setSnsSetting(SnsSettingKey::FooterAfter, '<b>footer</b>');
        Banner::create(['name' => 'top_after', 'is_use_html' => true, 'html' => '<b>banner</b>']);

        $design = Livewire::test(DesignSettings::class);
        $banner = Livewire::test(BannerSettings::class);

        $this->artisan('openpne:convert-operator-html')->assertSuccessful();

        $design->fillForm(['insert_bottom_markdown' => 'new'])->call('save')->assertHasNoErrors();
        $banner->call('save')->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_top_markdown', 'value' => '**insert**']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after_markdown', 'value' => '**footer**']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_bottom_markdown', 'value' => 'new']);
        $this->assertSame('**banner**', Banner::where('name', 'top_after')->value('markdown'));

        // The save showed the converted values, so emptying one now is the administrator's own change.
        $design->fillForm(['insert_top_markdown' => ''])->call('save')->assertHasNoErrors();
        $banner->fillForm(['top_after_markdown' => ''])->call('save')->assertHasNoErrors();
        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_top_markdown', 'value' => '']);
        $this->assertSame('', Banner::where('name', 'top_after')->value('markdown'));
    }

    public function test_a_save_from_a_page_opened_in_raw_mode_leaves_the_markdown_it_never_showed(): void
    {
        $this->setSnsSetting(SnsSettingKey::FooterAfter, '<b>footer</b>');
        config(['openpne.security.operator_raw_html' => true]);
        $design = Livewire::test(DesignSettings::class);

        config(['openpne.security.operator_raw_html' => false]);
        $this->artisan('openpne:convert-operator-html')->assertSuccessful();
        $design->call('save')->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after_markdown', 'value' => '**footer**']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'footer_before_markdown']);
    }

    public function test_a_page_opened_before_an_update_still_saves(): void
    {
        $this->setSnsSetting(SnsSettingKey::InsertTopMarkdown, 'old');
        Banner::create(['name' => 'top_after', 'is_use_html' => true, 'markdown' => 'old']);

        $this->asOpenedBeforeTheUpdate(Livewire::test(DesignSettings::class), ['storedMarkdown'])
            ->fillForm(['customizing_css' => 'a{}', 'insert_top_markdown' => '', 'insert_bottom_markdown' => 'new'])
            ->call('save')->assertHasNoErrors();
        $this->asOpenedBeforeTheUpdate(Livewire::test(BannerSettings::class), ['storedMarkdown'])
            ->fillForm(['top_after_markdown' => ''])
            ->call('save')->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'customizing_css', 'value' => 'a{}']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_top_markdown', 'value' => '']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_bottom_markdown', 'value' => 'new']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'footer_after_markdown']);
        $this->assertSame('', Banner::where('name', 'top_after')->value('markdown'));
    }

    public function test_a_page_opened_before_an_update_keeps_what_the_other_mode_stored(): void
    {
        $this->setSnsSetting(SnsSettingKey::PcHtmlTop, '<b>insert</b>');
        $this->setSnsSetting(SnsSettingKey::InsertTopMarkdown, '**insert**');

        foreach ([false, true] as $raw) {
            config(['openpne.security.operator_raw_html' => $raw]);
            $page = $this->asOpenedBeforeTheUpdate(Livewire::test(DesignSettings::class), ['storedMarkdown']);
            config(['openpne.security.operator_raw_html' => ! $raw]);

            $css = $raw ? 'a{}' : 'b{}';
            $page->set('data.customizing_css', $css)->call('save')->assertHasNoErrors();

            $this->assertDatabaseHas('sns_settings', ['key' => 'customizing_css', 'value' => $css]);
            $this->assertDatabaseHas('sns_settings', ['key' => 'pc_html_top', 'value' => '<b>insert</b>']);
            $this->assertDatabaseHas('sns_settings', ['key' => 'insert_top_markdown', 'value' => '**insert**']);
        }
    }

    /** In raw-HTML mode the banner page holds the Markdown it does not show, so its blank looks like a typed one. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_page_opened_before_an_update_keeps_what_was_converted_since(bool $raw): void
    {
        $this->setSnsSetting(SnsSettingKey::PcHtmlTop, '<b>insert</b>');
        $this->setSnsSetting(SnsSettingKey::FooterAfter, '<b>footer</b>');
        Banner::create(['name' => 'top_after', 'is_use_html' => true, 'html' => '<b>banner</b>']);

        config(['openpne.security.operator_raw_html' => $raw]);
        $design = $this->asOpenedBeforeTheUpdate(Livewire::test(DesignSettings::class), ['storedMarkdown']);
        $banner = $this->asOpenedBeforeTheUpdate(Livewire::test(BannerSettings::class), ['storedMarkdown']);

        config(['openpne.security.operator_raw_html' => false]);
        $this->artisan('openpne:convert-operator-html')->assertSuccessful();
        $design->set('data.customizing_css', 'a{}')->call('save')->assertHasNoErrors();
        $banner->set('data.top_before_mode', 'html')->call('save')->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'customizing_css', 'value' => 'a{}']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_top_markdown', 'value' => '**insert**']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after_markdown', 'value' => '**footer**']);
        $this->assertSame('**banner**', Banner::where('name', 'top_after')->value('markdown'));
        $this->assertTrue(Banner::where('name', 'top_before')->firstOrFail()->is_use_html);

        // The save showed the converted text, so emptying it now is the administrator's own change.
        $banner->fillForm(['top_after_markdown' => ''])->call('save')->assertHasNoErrors();
        $this->assertSame('', Banner::where('name', 'top_after')->value('markdown'));
    }

    /**
     * The page as an older release sent it, whose state lacks the properties added since.
     *
     * @param  list<string>  $added
     */
    private function asOpenedBeforeTheUpdate(Testable $page, array $added): Testable
    {
        $snapshot = $page->snapshot;
        foreach ($added as $property) {
            $this->assertArrayHasKey($property, $snapshot['data']);
            unset($snapshot['data'][$property]);
        }
        unset($snapshot['checksum']);
        $snapshot['checksum'] = Checksum::generate($snapshot);
        $page->snapshot = $snapshot;

        return $page;
    }

    public function test_a_stored_footer_set_back_to_the_default_is_saved(): void
    {
        $this->setSnsSetting(SnsSettingKey::FooterAfterMarkdown, 'custom');

        Livewire::test(DesignSettings::class)
            ->fillForm(['footer_after_markdown' => SnsSettingKey::FooterAfterMarkdown->default()])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after_markdown', 'value' => SnsSettingKey::FooterAfterMarkdown->default()]);
    }

    public function test_oversized_markdown_is_rejected(): void
    {
        Banner::create(['name' => 'top_after', 'is_use_html' => true]);

        Livewire::test(BannerSettings::class)
            ->fillForm(['top_after_markdown' => str_repeat('a', 65536)])
            ->call('save')
            ->assertHasErrors('data.top_after_markdown');

    }

    public function test_every_free_text_gadget_field_is_held_to_its_column(): void
    {

        config(['openpne.security.operator_raw_html' => true]);

        Banner::create(['name' => 'top_after', 'is_use_html' => true]);
        Livewire::test(BannerSettings::class)
            ->fillForm(['top_after_html' => str_repeat('a', 65536)])
            ->call('save')
            ->assertHasErrors('data.top_after_html');
    }
}
