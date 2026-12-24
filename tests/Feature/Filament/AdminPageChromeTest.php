<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\Auth\RegistrationMode;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The page-chrome conventions from docs/internals/admin-navigation.md: no section
 * heading repeats the page title.
 */
class AdminPageChromeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();

        // Open the gates that would otherwise drop screens from this sweep: InviteMembers needs a mode
        // that permits admin invites, the Appearance (Classic) screens need Classic served, and the
        // HTML insertion screen needs raw mode.
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, RegistrationMode::Invite->value);
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicDefault->value);
        config(['openpne.security.operator_raw_html' => true]);
    }

    /**
     * Read off the rendered page in both locales: any component may grow a heading, and %term%
     * substitution can collapse a distinct key onto the title.
     */
    public function test_no_heading_repeats_the_page_title(): void
    {
        foreach (['en', 'ja'] as $locale) {
            app()->setLocale($locale);

            foreach (Filament::getCurrentPanel()->getPages() as $page) {
                $this->assertTrue($page::canAccess(), "{$page} must be reachable for this sweep to cover it.");

                $component = Livewire::test($page);
                $title = trim((string) $component->instance()->getTitle());

                $this->assertSame(
                    1,
                    count(array_keys($this->headingsIn($component->html()), $title, true)),
                    "{$page} must name \"{$title}\" in exactly one heading — its own, not a section repeating it.",
                );
            }
        }
    }

    /**
     * The text of every heading element on the page, whitespace-collapsed and unescaped so it compares
     * against a raw title.
     *
     * @return list<string>
     */
    private function headingsIn(string $html): array
    {
        preg_match_all('/<(h[1-6])\b[^>]*>(.*?)<\/\1>/s', $html, $matches, PREG_SET_ORDER);

        return array_map(
            fn (array $match): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($match[2])))),
            $matches,
        );
    }
}
