<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\OAuth\OAuthTestCase;

/** Every page that imports ReauthDialog must be listed, so its `reauth` state is checked for the passkey offer. */
class ReauthPasskeyOfferTest extends OAuthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
    }

    /** The admin panel's entry draws its own form, not the dialog. */
    private const DIALOG_PAGES = [
        'auth/oauth-authorize',
        'member/config/ai/show',
        'member/config/email',
        'member/config/external-accounts',
        'member/config/mfa',
        'member/config/passkeys',
        'member/config/password-help',
        'member/config/password',
        'member/config/recovery-codes',
        'member/config/withdrawal',
    ];

    /** @return array<string, array{string}> */
    public static function stepUpPages(): array
    {
        $pages = ['auth/admin-entry' => ['auth/admin-entry']];
        foreach (self::DIALOG_PAGES as $page) {
            $pages[$page] = [$page];
        }

        return $pages;
    }

    private function url(string $page, Member $viewer): string
    {
        return match ($page) {
            'auth/admin-entry' => route('member.admin_entry'),
            'auth/oauth-authorize' => $this->authorizeUrl($this->registerClient()['client_id'], $this->pkce()[1]),
            'member/config/ai/show' => route('member.config.ai.show', Member::factory()->aiAccount($viewer)->create()),
            default => '/'.$page,
        };
    }

    #[DataProvider('stepUpPages')]
    public function test_the_page_offers_a_passkey_to_a_member_who_has_one(string $page): void
    {
        config(['openpne.sign_in_providers.google' => ['client_id' => 'x', 'client_secret' => 'y']]);
        $viewer = $this->createAdmin();
        $this->logInMember($viewer);

        $this->get($this->url($page, $viewer))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component($page)
            ->where('reauth.passkey', false));

        $viewer->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);

        $this->get($this->url($page, $viewer))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component($page)
            ->where('reauth.passkey', true));
    }

    public function test_every_page_that_imports_the_reauth_dialog_is_listed(): void
    {
        $root = resource_path('js');
        $drawing = [];

        foreach (File::allFiles($root) as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());
            $source = $file->getContents();

            if (preg_match('/\.tsx?$/', $path) && ! preg_match('/\.test\.tsx?$/', $path) && $path !== 'components/reauth-dialog.tsx'
                && preg_match('/import\s*\{[^}]*\bReauthDialog\b[^}]*\}\s*from\s*[\'"][^\'"]*\/reauth-dialog[\'"]/', $source)) {
                $drawing[] = $path;
            }
        }

        sort($drawing);
        $this->assertSame(['components/password-helpers.tsx', ...array_map(fn (string $page): string => "pages/{$page}.tsx", self::DIALOG_PAGES)], $drawing);
    }
}
