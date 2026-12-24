<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\Auth\RegistrationMode;
use App\Filament\Pages\AiSettings;
use App\Filament\Pages\BannerSettings;
use App\Filament\Pages\BrandingSettings;
use App\Filament\Pages\DesignSettings;
use App\Filament\Pages\DiarySettings;
use App\Filament\Pages\FeatureSettings;
use App\Filament\Pages\GadgetLayoutSettings;
use App\Filament\Pages\GroupSettings;
use App\Filament\Pages\HtmlInsertionSettings;
use App\Filament\Pages\ImageSettings;
use App\Filament\Pages\InviteMembers;
use App\Filament\Pages\LandingPageSettings;
use App\Filament\Pages\LinkCardSettings;
use App\Filament\Pages\LoginScreenSettings;
use App\Filament\Pages\MemberPrivacySettings;
use App\Filament\Pages\RegistrationSettings;
use App\Filament\Pages\SitePolicySettings;
use App\Filament\Pages\SnsBaseSettings;
use App\Filament\Pages\StickerSettings;
use App\Filament\Pages\TermSettings;
use App\Filament\Pages\ThemeSettings;
use App\Filament\Pages\TimelineSettings;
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
        AiSettings::class => ['ai_account_limit' => 5],
        BannerSettings::class => ['top_before_mode' => 'html'],
        BrandingSettings::class => ['brand_color' => '#123456'],
        DesignSettings::class => ['customizing_css' => 'body { color: red }'],
        DiarySettings::class => ['diary_search_enabled' => false],
        FeatureSettings::class => ['feature_diary_enabled' => false],
        GadgetLayoutSettings::class => ['gadget_home_layout' => 'layoutB'],
        GroupSettings::class => ['group_topic_comment_reply' => true],
        HtmlInsertionSettings::class => ['modern_html_head' => '<meta name="a" content="b">'],
        ImageSettings::class => ['image_upload_browser_shrink' => false],
        InviteMembers::class => ['emails' => 'someone@example.com'],
        LandingPageSettings::class => ['home_notice' => 'お知らせ'],
        LinkCardSettings::class => ['youtube_embed_enabled' => false],
        LoginScreenSettings::class => ['login_message' => 'Hello'],
        MemberPrivacySettings::class => ['allow_web_public_age' => true],
        RegistrationSettings::class => ['registration_mode' => 'closed'],
        SitePolicySettings::class => ['user_agreement' => 'Terms'],
        SnsBaseSettings::class => ['sns_title' => 'A title'],
        StickerSettings::class => ['sticker_words' => 'Hello'],
        TermSettings::class => ['ja__friend' => '友だち'],
        ThemeSettings::class => ['classic_theme' => 'cerulean'],
        TimelineSettings::class => ['timeline_posting_enabled' => false],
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
