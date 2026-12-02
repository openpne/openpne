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

/** Keyed on the files that draw ReauthFields, so a new step-up page cannot arrive without its passkey offer. */
class ReauthPasskeyOfferTest extends OAuthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
    }

    /** @return array<string, array{0: string}> */
    public static function stepUpPages(): array
    {
        $pages = [
            'auth/admin-entry',
            'auth/oauth-authorize',
            'member/config',
            'member/config/ai/show',
            'member/config/email',
            'member/config/mfa',
            'member/config/passkeys',
            'member/config/password',
            'member/config/recovery-codes',
            'member/config/withdrawal',
        ];

        return array_combine($pages, array_map(fn (string $page): array => [$page], $pages));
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
        $viewer = $this->createAdmin();
        $this->actingAs($viewer, 'member');

        $this->get($this->url($page, $viewer))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component($page)
            ->where('auth.user.hasPasskey', false));

        $viewer->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);

        $this->get($this->url($page, $viewer))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component($page)
            ->where('auth.user.hasPasskey', true));
    }

    public function test_every_file_that_draws_the_reauth_fields_is_a_listed_page(): void
    {
        $root = resource_path('js');
        $drawing = [];

        foreach (File::allFiles($root) as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());
            $source = $file->getContents();

            if (preg_match('/\.tsx?$/', $path) && ! preg_match('/\.test\.tsx?$/', $path) && $path !== 'components/reauth-fields.tsx'
                && preg_match('/from\s+[\'"][^\'"]*\/reauth-fields[\'"]/', $source) && str_contains($source, '<ReauthFields')) {
                $drawing[] = $path;
            }
        }

        sort($drawing);
        $this->assertSame(array_map(fn (string $page): string => "pages/{$page}.tsx", array_keys(self::stepUpPages())), $drawing);
    }
}
