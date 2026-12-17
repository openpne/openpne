<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The global SNS settings store: an absent row resolves to the key default (which may itself fall
 * back to env/config), a stored row overrides it, and the resolved map is cached until cleared.
 */
class SnsSettingServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_absent_row_resolves_to_the_key_default(): void
    {
        $service = app(SnsSettingService::class);

        $this->assertSame((string) config('app.name'), $service->get(SnsSettingKey::SnsName));
        $this->assertSame('', $service->get(SnsSettingKey::SnsTitle));
        $this->assertSame((string) config('mail.from.address'), $service->get(SnsSettingKey::AdminMailAddress));
    }

    public function test_stored_row_overrides_the_default(): void
    {
        DB::table('sns_settings')->insert(['key' => 'sns_name', 'value' => 'My Group']);

        $this->assertSame('My Group', app(SnsSettingService::class)->get(SnsSettingKey::SnsName));
    }

    public function test_resolved_map_is_cached_until_cleared(): void
    {
        $service = app(SnsSettingService::class);

        // First read caches the (empty) override map.
        $this->assertSame((string) config('app.name'), $service->get(SnsSettingKey::SnsName));

        DB::table('sns_settings')->insert(['key' => 'sns_name', 'value' => 'My Group']);

        // Still the cached default until the cache is dropped.
        $this->assertSame((string) config('app.name'), $service->get(SnsSettingKey::SnsName));

        $service->clearCache();

        $this->assertSame('My Group', $service->get(SnsSettingKey::SnsName));
    }

    public function test_captcha_enabled_decodes_fail_closed(): void
    {
        // Only an explicit '0' disables the challenge; a malformed stored value keeps it on.
        DB::table('sns_settings')->updateOrInsert(['key' => 'captcha_enabled'], ['value' => 'garbage']);
        app(SnsSettingService::class)->clearCache();

        $this->assertTrue(app(SnsSettingService::class)->get(SnsSettingKey::CaptchaEnabled));
    }

    public function test_the_login_screen_message_stays_out_of_the_core_cache(): void
    {
        // The core map is deserialized on every request (sns_name() is shared to Modern too), so a
        // TEXT-sized message must live in its own entry — reading it must not pull it into the core one.
        DB::table('sns_settings')->insert(['key' => 'login_message', 'value' => str_repeat('a', 1000)]);
        $service = app(SnsSettingService::class);
        $service->clearCache();

        $this->assertSame(str_repeat('a', 1000), $service->get(SnsSettingKey::LoginMessage));
        // Prime the core tier too, so the assertion is about what it holds, not about it being unbuilt.
        $service->get(SnsSettingKey::SnsName);

        $this->assertArrayNotHasKey('login_message', (array) Cache::get('sns_settings'));
        $this->assertArrayHasKey('login_message', (array) Cache::get('sns_settings:login_screen'));
    }

    public function test_the_modern_inserts_stay_out_of_the_core_cache_and_are_dropped_with_the_rest(): void
    {
        DB::table('sns_settings')->insert(['key' => 'modern_html_body_end', 'value' => str_repeat('a', 1000)]);
        $service = app(SnsSettingService::class);
        $service->clearCache();

        $this->assertSame(str_repeat('a', 1000), $service->get(SnsSettingKey::ModernHtmlBodyEnd));
        $service->get(SnsSettingKey::SnsName);
        $this->assertArrayNotHasKey('modern_html_body_end', (array) Cache::get('sns_settings'));

        DB::table('sns_settings')->where('key', 'modern_html_body_end')->update(['value' => 'b']);
        $service->clearCache();

        $this->assertSame('b', $service->get(SnsSettingKey::ModernHtmlBodyEnd));
    }

    public function test_the_home_notice_stays_out_of_the_core_cache_and_is_dropped_with_the_rest(): void
    {
        DB::table('sns_settings')->insert(['key' => 'home_notice', 'value' => str_repeat('a', 1000)]);
        $service = app(SnsSettingService::class);
        $service->clearCache();

        $this->assertSame(str_repeat('a', 1000), $service->get(SnsSettingKey::HomeNotice));
        $service->get(SnsSettingKey::SnsName);
        $this->assertArrayNotHasKey('home_notice', (array) Cache::get('sns_settings'));

        DB::table('sns_settings')->where('key', 'home_notice')->update(['value' => 'b']);
        $service->clearCache();

        $this->assertSame('b', $service->get(SnsSettingKey::HomeNotice));
    }

    public function test_from_op3_source_name_resolves_known_keys_only(): void
    {
        $this->assertSame(SnsSettingKey::SnsName, SnsSettingKey::fromOp3SourceName('sns_name'));
        $this->assertSame(SnsSettingKey::AdminMailAddress, SnsSettingKey::fromOp3SourceName('admin_mail_address'));
        $this->assertNull(SnsSettingKey::fromOp3SourceName('enable_pc'));
    }

    public function test_registration_mode_has_no_single_op3_source_column(): void
    {
        // A post-walk pass composes it from several source rows; a 1:1 copy of one would bypass that mapping.
        $this->assertNull(SnsSettingKey::RegistrationMode->op3SourceName());
        $this->assertNull(SnsSettingKey::fromOp3SourceName('enable_registration'));
        $this->assertNull(SnsSettingKey::fromOp3SourceName('op_auth_MailAddress_plugin_invite_mode'));
    }
}
