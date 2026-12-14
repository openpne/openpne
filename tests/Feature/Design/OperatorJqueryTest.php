<?php

declare(strict_types=1);

namespace Tests\Feature\Design;

use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesViteAsset;
use Tests\TestCase;

class OperatorJqueryTest extends TestCase
{
    use FakesViteAsset;
    use RefreshDatabase;

    private const TAG = '/vite-fake/node_modules/jquery/dist/jquery.min.js';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeViteAsset();
    }

    /** @return array<string, array{bool, bool, bool}> */
    public static function switches(): array
    {
        return [
            'both on' => [true, true, true],
            'raw only' => [true, false, false],
            'jquery only' => [false, true, false],
            'both off' => [false, false, false],
        ];
    }

    #[DataProvider('switches')]
    public function test_classic_loads_jquery_only_on_a_raw_site_that_opted_in(bool $raw, bool $jquery, bool $expected): void
    {
        config(['openpne.security.operator_raw_html' => $raw, 'openpne.security.operator_jquery' => $jquery]);

        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertSame($expected, str_contains($html, self::TAG));
    }

    public function test_jquery_loads_before_the_head_insert_and_without_defer(): void
    {
        config(['openpne.security.operator_raw_html' => true, 'openpne.security.operator_jquery' => true]);
        $this->setSnsSetting(SnsSettingKey::PcHtmlHead, '<script>window.opHead = 1;</script>');

        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('<script src="'.self::TAG.'"></script>', $html);
        $this->assertLessThan(strpos($html, 'window.opHead'), strpos($html, self::TAG));
    }

    public function test_a_missing_manifest_entry_prints_nothing_and_the_page_renders(): void
    {
        config(['openpne.security.operator_raw_html' => true, 'openpne.security.operator_jquery' => true]);
        $this->fakeViteAsset(missing: true);
        Exceptions::fake();
        Log::spy();

        $this->get('/login')->assertOk()->assertDontSee('jquery.min', false);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'OPENPNE_OPERATOR_JQUERY'));
        Exceptions::assertNothingReported();
    }

    public function test_the_classic_error_page_loads_it_too(): void
    {
        config(['openpne.security.operator_raw_html' => true, 'openpne.security.operator_jquery' => true]);
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'classic_default');

        $this->actingAs(Member::factory()->create())->get('/diary/999999')
            ->assertNotFound()
            ->assertSee('id="page_default_error"', false)
            ->assertSee(self::TAG, false);
    }
}
