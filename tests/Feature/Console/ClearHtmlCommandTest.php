<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\AdminOperation;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClearHtmlCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_the_texts_and_empties_only_the_named_one(): void
    {
        $settings = app(SnsSettingService::class);
        $settings->put(SnsSettingKey::PcHtmlHead, "<script>var a = 1;\e[2J");
        $settings->put(SnsSettingKey::ModernHtmlHead, '<meta name="x">');

        $this->artisan('openpne:clear-html')
            ->expectsOutputToContain('22 bytes')
            ->expectsOutputToContain('OPENPNE_OPERATOR_RAW_HTML is off')
            ->assertSuccessful();
        $this->assertDatabaseCount('admin_operations', 0);

        $this->artisan('openpne:clear-html', ['item' => 'pc_html_head'])
            ->expectsOutputToContain('<script>var a = 1;[2J')
            ->assertSuccessful();

        $this->assertSame('', $settings->get(SnsSettingKey::PcHtmlHead));
        $this->assertSame('<meta name="x">', $settings->get(SnsSettingKey::ModernHtmlHead));
        $this->assertSame(['items' => ['pc_html_head']], AdminOperation::query()->sole()->details);
    }

    public function test_a_text_emptied_by_hand_leaves_the_pages_too(): void
    {
        $settings = app(SnsSettingService::class);
        $settings->put(SnsSettingKey::PcHtmlHead, '<script>');
        $settings->get(SnsSettingKey::PcHtmlHead);
        DB::table('sns_settings')->where('key', 'pc_html_head')->update(['value' => '']);
        $this->assertSame('<script>', $settings->get(SnsSettingKey::PcHtmlHead));

        $this->artisan('openpne:clear-html', ['item' => 'pc_html_head'])->expectsOutputToContain('already empty')->assertSuccessful();

        $this->assertSame('', $settings->get(SnsSettingKey::PcHtmlHead));
    }

    public function test_it_touches_no_other_setting(): void
    {
        app(SnsSettingService::class)->put(SnsSettingKey::SnsName, 'Cyclists');

        $this->artisan('openpne:clear-html', ['item' => 'sns_name'])->assertFailed();
        $this->artisan('openpne:clear-html', ['item' => 'pc_html_top'])->expectsOutputToContain('already empty')->assertSuccessful();

        $this->assertSame('Cyclists', app(SnsSettingService::class)->get(SnsSettingKey::SnsName));
        $this->assertDatabaseCount('admin_operations', 0);
    }
}
