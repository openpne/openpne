<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\BannerSettings;
use App\Filament\Pages\DesignSettings;
use App\Filament\Pages\ThemeSettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassicScreensClassicOnlyTest extends TestCase
{
    use RefreshDatabase;

    private const CLASSIC_PAGES = [DesignSettings::class, BannerSettings::class, ThemeSettings::class];

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_classic_screens_stay_reachable_under_classic_only(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);

        foreach (self::CLASSIC_PAGES as $screen) {
            $this->assertTrue($screen::canAccess(), "{$screen} should be accessible under classic_only");
            $this->get($screen::getUrl())->assertOk();
        }
    }
}
