<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\BannerSettings;
use App\Filament\Pages\DesignSettings;
use App\Filament\Resources\Gadgets\Pages\CreateGadget;
use App\Filament\Resources\Gadgets\Pages\EditGadget;
use App\Models\Banner;
use App\Models\Gadget;
use App\Models\GadgetConfig;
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
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'freeArea', 'sort_order' => 0]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'value', 'value' => '<b>gadget</b>']);

        $design = Livewire::test(DesignSettings::class);
        $banner = Livewire::test(BannerSettings::class);
        $edit = Livewire::test(EditGadget::class, ['record' => $gadget->getKey()]);

        $this->artisan('openpne:convert-operator-html')->assertSuccessful();

        $design->fillForm(['insert_bottom_markdown' => 'new'])->call('save')->assertHasNoErrors();
        $banner->call('save')->assertHasNoErrors();
        $edit->fillForm(['sort_order' => 20])->call('save')->assertHasNoFormErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_top_markdown', 'value' => '**insert**']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after_markdown', 'value' => '**footer**']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_bottom_markdown', 'value' => 'new']);
        $this->assertSame('**banner**', Banner::where('name', 'top_after')->value('markdown'));
        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $gadget->id, 'name' => 'value_markdown', 'value' => '**gadget**']);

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
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'freeArea', 'sort_order' => 0]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'value_markdown', 'value' => 'old']);

        $this->asOpenedBeforeTheUpdate(Livewire::test(DesignSettings::class), ['storedMarkdown'])
            ->fillForm(['customizing_css' => 'a{}', 'insert_top_markdown' => '', 'insert_bottom_markdown' => 'new'])
            ->call('save')->assertHasNoErrors();
        $this->asOpenedBeforeTheUpdate(Livewire::test(BannerSettings::class), ['storedMarkdown'])
            ->fillForm(['top_after_markdown' => ''])
            ->call('save')->assertHasNoErrors();
        $this->asOpenedBeforeTheUpdate(Livewire::test(EditGadget::class, ['record' => $gadget->getKey()]), ['markdownStored'])
            ->fillForm(['config_value_markdown' => ''])
            ->call('save')->assertHasNoFormErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'customizing_css', 'value' => 'a{}']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_top_markdown', 'value' => '']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_bottom_markdown', 'value' => 'new']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'footer_after_markdown']);
        $this->assertSame('', Banner::where('name', 'top_after')->value('markdown'));
        $this->assertSame('', (string) GadgetConfig::where(['gadget_id' => $gadget->id, 'name' => 'value_markdown'])->value('value'));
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

    public function test_a_gadget_opened_before_an_update_keeps_a_body_its_form_did_not_have(): void
    {
        config(['openpne.security.operator_raw_html' => true]);
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'freeArea', 'sort_order' => 0]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'value', 'value' => '<b>body</b>']);
        $page = $this->asOpenedBeforeTheUpdate(Livewire::test(EditGadget::class, ['record' => $gadget->getKey()]), ['markdownStored']);

        config(['openpne.security.operator_raw_html' => false]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'value_markdown', 'value' => '**body**']);
        $page->set('data.sort_order', 5)->call('save')->assertHasNoFormErrors();

        $this->assertSame(5, $gadget->refresh()->sort_order);
        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $gadget->id, 'name' => 'value_markdown', 'value' => '**body**']);
    }

    /** In raw-HTML mode the banner page holds the Markdown it does not show, so its blank looks like a typed one. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_page_opened_before_an_update_keeps_what_was_converted_since(bool $raw): void
    {
        $this->setSnsSetting(SnsSettingKey::PcHtmlTop, '<b>insert</b>');
        $this->setSnsSetting(SnsSettingKey::FooterAfter, '<b>footer</b>');
        Banner::create(['name' => 'top_after', 'is_use_html' => true, 'html' => '<b>banner</b>']);
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'freeArea', 'sort_order' => 0]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'value', 'value' => '<b>gadget</b>']);

        config(['openpne.security.operator_raw_html' => $raw]);
        $design = $this->asOpenedBeforeTheUpdate(Livewire::test(DesignSettings::class), ['storedMarkdown']);
        $banner = $this->asOpenedBeforeTheUpdate(Livewire::test(BannerSettings::class), ['storedMarkdown']);
        $edit = $this->asOpenedBeforeTheUpdate(Livewire::test(EditGadget::class, ['record' => $gadget->getKey()]), ['markdownStored']);

        config(['openpne.security.operator_raw_html' => false]);
        $this->artisan('openpne:convert-operator-html')->assertSuccessful();
        $design->set('data.customizing_css', 'a{}')->call('save')->assertHasNoErrors();
        $banner->set('data.top_before_mode', 'html')->call('save')->assertHasNoErrors();
        $edit->set('data.sort_order', 5)->call('save')->assertHasNoFormErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'customizing_css', 'value' => 'a{}']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'insert_top_markdown', 'value' => '**insert**']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after_markdown', 'value' => '**footer**']);
        $this->assertSame('**banner**', Banner::where('name', 'top_after')->value('markdown'));
        $this->assertTrue(Banner::where('name', 'top_before')->firstOrFail()->is_use_html);
        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $gadget->id, 'name' => 'value_markdown', 'value' => '**gadget**']);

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

    /** The first two have only the HTML row, as raw-HTML mode leaves them, and their save changes nothing but the order. */
    public function test_saving_a_gadget_leaves_a_body_nobody_wrote_unconverted(): void
    {
        $info = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'informationBox', 'sort_order' => 0]);
        GadgetConfig::create(['gadget_id' => $info->id, 'name' => 'value', 'value' => '<b>info</b>']);
        $free = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'freeArea', 'sort_order' => 1]);
        GadgetConfig::create(['gadget_id' => $free->id, 'name' => 'title', 'value' => 'Notice']);
        GadgetConfig::create(['gadget_id' => $free->id, 'name' => 'value', 'value' => '<b>free</b>']);
        $emptied = Gadget::create(['context' => 'sidebanner', 'zone' => 'contents', 'name' => 'informationBox', 'sort_order' => 2]);
        GadgetConfig::create(['gadget_id' => $emptied->id, 'name' => 'value', 'value' => '<b>emptied</b>']);
        GadgetConfig::create(['gadget_id' => $emptied->id, 'name' => 'value_markdown', 'value' => 'old']);

        foreach ([$info, $free] as $gadget) {
            Livewire::test(EditGadget::class, ['record' => $gadget->getKey()])
                ->fillForm(['sort_order' => 20])
                ->call('save')
                ->assertHasNoFormErrors();
        }
        Livewire::test(EditGadget::class, ['record' => $emptied->getKey()])
            ->fillForm(['config_value_markdown' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->artisan('openpne:convert-operator-html')->assertSuccessful();

        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $info->id, 'name' => 'value_markdown', 'value' => '**info**']);
        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $free->id, 'name' => 'value_markdown', 'value' => '**free**']);
        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $free->id, 'name' => 'title', 'value' => 'Notice']);
        $this->assertSame(1, GadgetConfig::where(['gadget_id' => $emptied->id, 'name' => 'value_markdown'])->count());
        $this->assertSame('', (string) GadgetConfig::where(['gadget_id' => $emptied->id, 'name' => 'value_markdown'])->value('value'));
    }

    public function test_oversized_markdown_is_rejected(): void
    {
        Banner::create(['name' => 'top_after', 'is_use_html' => true]);

        Livewire::test(BannerSettings::class)
            ->fillForm(['top_after_markdown' => str_repeat('a', 65536)])
            ->call('save')
            ->assertHasErrors('data.top_after_markdown');

        Livewire::test(CreateGadget::class)
            ->fillForm(['context' => 'home', 'name' => 'freeArea', 'zone' => 'contents', 'sort_order' => 10, 'config_value_markdown' => str_repeat('a', 65536)])
            ->call('create')
            ->assertHasFormErrors(['config_value_markdown']);
    }

    public function test_every_free_text_gadget_field_is_held_to_its_column(): void
    {
        Livewire::test(CreateGadget::class)
            ->fillForm(['context' => 'home', 'name' => 'linkListBox', 'zone' => 'contents', 'sort_order' => 10,
                'config_title' => str_repeat('a', 65536), 'config_url1' => 'https://example.test/'.str_repeat('a', 65536)])
            ->call('create')
            ->assertHasFormErrors(['config_title', 'config_url1']);

        config(['openpne.security.operator_raw_html' => true]);

        Livewire::test(CreateGadget::class)
            ->fillForm(['context' => 'home', 'name' => 'freeArea', 'zone' => 'contents', 'sort_order' => 10, 'config_value' => str_repeat('a', 65536)])
            ->call('create')
            ->assertHasFormErrors(['config_value']);

        Banner::create(['name' => 'top_after', 'is_use_html' => true]);
        Livewire::test(BannerSettings::class)
            ->fillForm(['top_after_html' => str_repeat('a', 65536)])
            ->call('save')
            ->assertHasErrors('data.top_after_html');
    }

    public function test_the_gadget_text_cap_counts_bytes_not_characters(): void
    {
        $atCap = str_repeat('😀', 16383).'abc';

        Livewire::test(CreateGadget::class)
            ->fillForm(['context' => 'home', 'name' => 'linkListBox', 'zone' => 'contents', 'sort_order' => 10, 'config_title' => $atCap])
            ->call('create')
            ->assertHasNoFormErrors(['config_title']);

        Livewire::test(CreateGadget::class)
            ->fillForm(['context' => 'home', 'name' => 'linkListBox', 'zone' => 'contents', 'sort_order' => 10, 'config_title' => $atCap.'a'])
            ->call('create')
            ->assertHasFormErrors(['config_title']);
    }

    public function test_a_gadget_is_created_with_a_markdown_body(): void
    {
        Livewire::test(CreateGadget::class)
            ->fillForm(['context' => 'home', 'name' => 'freeArea', 'zone' => 'contents', 'sort_order' => 10, 'config_title' => 'Notice', 'config_value_markdown' => '**Hello**'])
            ->assertFormFieldDoesNotExist('config_value')
            ->call('create')
            ->assertHasNoFormErrors();

        $gadget = Gadget::query()->where('name', 'freeArea')->firstOrFail();
        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $gadget->id, 'name' => 'value_markdown', 'value' => '**Hello**']);
        $this->assertDatabaseMissing('gadget_configs', ['gadget_id' => $gadget->id, 'name' => 'value']);
    }

    public function test_editing_a_gadget_shows_its_html_read_only_and_leaves_it(): void
    {
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'informationBox', 'sort_order' => 0]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'value', 'value' => self::SCRIPT]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'value_markdown', 'value' => 'old']);

        Livewire::test(EditGadget::class, ['record' => $gadget->getKey()])
            ->assertFormFieldDisabled('config_value')
            ->assertSchemaStateSet(['config_value' => self::SCRIPT])
            ->assertDontSee(self::SCRIPT, false)
            ->fillForm(['config_value_markdown' => 'new'])
            ->set('data.config_value', 'tampered')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $gadget->id, 'name' => 'value_markdown', 'value' => 'new']);
        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $gadget->id, 'name' => 'value', 'value' => self::SCRIPT]);
    }

    public function test_only_the_home_information_box_points_at_the_modern_notice_in_either_mode(): void
    {
        app()->setLocale('en');
        $pointer = 'The Modern home shows a notice of its own';
        $home = Gadget::create(['context' => 'home', 'zone' => 'top', 'name' => 'informationBox', 'sort_order' => 0]);
        $freeArea = Gadget::create(['context' => 'home', 'zone' => 'top', 'name' => 'freeArea', 'sort_order' => 1]);
        $sideBanner = Gadget::create(['context' => 'sidebanner', 'zone' => 'contents', 'name' => 'informationBox', 'sort_order' => 0]);

        foreach ([false, true] as $raw) {
            config(['openpne.security.operator_raw_html' => $raw, 'openpne.surface_mode' => 'classic_default']);

            Livewire::test(EditGadget::class, ['record' => $home->getKey()])->assertSee($pointer);
            Livewire::test(EditGadget::class, ['record' => $freeArea->getKey()])->assertDontSee($pointer);
            Livewire::test(EditGadget::class, ['record' => $sideBanner->getKey()])->assertDontSee($pointer);

            config(['openpne.surface_mode' => 'classic_only']);
            Livewire::test(EditGadget::class, ['record' => $home->getKey()])->assertDontSee($pointer);
        }
    }

    public function test_only_the_login_free_area_points_at_the_modern_login_message(): void
    {
        app()->setLocale('en');
        $pointer = 'The Modern login screen shows a message of its own';
        $login = Gadget::create(['context' => 'login', 'zone' => 'top', 'name' => 'freeArea', 'sort_order' => 0]);
        $homeFreeArea = Gadget::create(['context' => 'home', 'zone' => 'top', 'name' => 'freeArea', 'sort_order' => 0]);

        config(['openpne.surface_mode' => 'classic_default']);
        Livewire::test(EditGadget::class, ['record' => $login->getKey()])->assertSee($pointer);
        Livewire::test(EditGadget::class, ['record' => $homeFreeArea->getKey()])->assertDontSee($pointer);

        config(['openpne.surface_mode' => 'classic_only']);
        Livewire::test(EditGadget::class, ['record' => $login->getKey()])->assertDontSee($pointer);
    }
}
