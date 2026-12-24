<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\Stickers\StickerLook;
use App\Filament\Pages\StickerSettings;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class StickerSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const WORDS = 'data.sticker_words';

    private const LOOKS = 'data.sticker_looks';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
    }

    public function test_the_words_and_looks_are_tidied_and_round_trip(): void
    {
        Livewire::test(StickerSettings::class)
            ->set(self::WORDS, " 承知しました　\r\n　\r\nおつかれさまです\r\n承知しました\r\n")
            ->set(self::LOOKS, ['neon', 'pop'])
            ->call('save')
            ->assertHasNoErrors();

        $settings = app(SnsSettingService::class);
        $this->assertSame("承知しました\nおつかれさまです", $settings->get(SnsSettingKey::StickerWords));
        $this->assertSame(['pop', 'neon'], $settings->get(SnsSettingKey::StickerLooks));
        Livewire::test(StickerSettings::class)->assertSet(self::LOOKS, ['pop', 'neon']);
    }

    public function test_the_standard_words_saved_as_they_stand_still_follow_each_readers_language(): void
    {
        app()->setLocale('ja');
        Livewire::test(StickerSettings::class)->assertSet(self::WORDS, fn (string $words): bool => str_starts_with($words, "了解です\n"))->call('save')->assertHasNoErrors();

        $this->assertSame('', DB::table('sns_settings')->where('key', 'sticker_words')->value('value'));
        app()->setLocale('en');
        $this->assertStringStartsWith("Got it\n", app(SnsSettingService::class)->get(SnsSettingKey::StickerWords));
    }

    public function test_emptied_words_go_back_to_the_standard_ones(): void
    {
        $this->setSnsSetting(SnsSettingKey::StickerWords, 'Only this');
        Livewire::test(StickerSettings::class)->set(self::WORDS, "\n　")->call('save')->assertHasNoErrors();
        app()->setLocale('en');

        $this->assertStringStartsWith("Got it\n", app(SnsSettingService::class)->get(SnsSettingKey::StickerWords));
    }

    public function test_what_no_sticker_can_hold_is_refused(): void
    {
        foreach ([
            [self::WORDS, "fine\n".str_repeat('あ', 13)],
            [self::WORDS, implode("\n", range(1, 21))],
            [self::LOOKS, []],
            [self::LOOKS, ['nope']],
        ] as [$field, $value]) {
            Livewire::test(StickerSettings::class)->set($field, $value)->call('save')->assertHasErrors($field === self::LOOKS && $value !== [] ? 'data.sticker_looks.0' : $field);
        }

        $this->assertSame(StickerLook::values(), app(SnsSettingService::class)->get(SnsSettingKey::StickerLooks));
    }
}
