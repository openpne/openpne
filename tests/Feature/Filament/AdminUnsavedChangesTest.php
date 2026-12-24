<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\Auth\RegistrationMode;
use App\Filament\Pages\BannerSettings;
use App\Filament\Pages\BrandingSettings;
use App\Filament\Pages\DesignSettings;
use App\Filament\Pages\InviteMembers;
use App\Filament\Pages\TermSettings;
use App\Filament\Pages\ThemeSettings;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** The browser asks before a page is left when its form no longer matches the hash the page remembers. */
class AdminUnsavedChangesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * An edit each page takes: a save of the values already stored would hide a page that remembers
     * nothing after it.
     *
     * @var array<class-string, array<string, mixed>>
     */
    private const EDITS = [
        BannerSettings::class => ['top_before_mode' => 'html'],
        BrandingSettings::class => ['brand_color' => '#123456'],
        DesignSettings::class => ['customizing_css' => 'body { color: red }'],
        InviteMembers::class => ['emails' => 'someone@example.com'],
        TermSettings::class => ['ja__friend' => '友だち'],
        ThemeSettings::class => ['classic_theme' => 'cerulean'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();

        // Open the gates that would otherwise drop screens from this sweep.
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, RegistrationMode::Invite->value);
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicDefault->value);
        config(['openpne.security.operator_raw_html' => true]);
    }

    public function test_every_page_with_a_form_remembers_what_it_showed_and_what_it_saved(): void
    {
        Mail::fake();

        $pages = array_values(array_filter(Filament::getCurrentPanel()->getPages(), static fn (string $page): bool => property_exists($page, 'data')));
        $this->assertEqualsCanonicalizing(array_keys(self::EDITS), $pages);

        foreach (self::EDITS as $class => $edit) {
            $page = Livewire::test($class);
            $this->assertRemembered($page, "{$class} as opened");

            $page->fillForm($edit);
            $this->assertNotRemembered($page, "{$class} edited");

            $page->call($class === InviteMembers::class ? 'send' : 'save')->assertHasNoErrors();
            $this->assertRemembered($page, "{$class} saved");
        }
    }

    private function assertRemembered(Testable $page, string $what): void
    {
        $this->assertSame($this->hashInTheBrowser($page), $page->get('savedDataHash'), $what);
    }

    private function assertNotRemembered(Testable $page, string $what): void
    {
        $this->assertNotSame($this->hashInTheBrowser($page), $page->get('savedDataHash'), $what);
    }

    /** What Filament's unsaved-changes-alert.js computes over the state the page holds. */
    private function hashInTheBrowser(Testable $page): string
    {
        return md5(str_replace('\\', '', json_encode($page->get('data'), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
    }
}
