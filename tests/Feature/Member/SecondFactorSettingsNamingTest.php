<?php

namespace Tests\Feature\Member;

use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SecondFactorSettingsNamingTest extends TestCase
{
    use RefreshDatabase;

    /** @return iterable<string, array{bool, bool}> */
    public static function members(): iterable
    {
        yield 'password only' => [false, false];
        yield 'passkey only' => [true, false];
        yield 'authenticator app only' => [false, true];
        yield 'both' => [true, true];
    }

    private function member(bool $passkey, bool $totp): Member
    {
        $member = Member::factory()->create();
        if ($passkey) {
            $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        }
        if ($totp) {
            app(EnableTwoFactorAuthentication::class)($member, force: true);
            $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();
        }

        return $member->fresh();
    }

    #[DataProvider('members')]
    public function test_the_classic_menu_lists_each_factor_by_its_own_name(bool $passkey, bool $totp): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $this->actingAs($this->member($passkey, $totp), 'member');

        foreach (['', '?category=passkey', '?category=mfa', '?category=recoveryCodes'] as $query) {
            $this->get('/member/config'.$query)
                ->assertOk()
                ->assertSeeInOrder([__('Passkeys'), __('Password'), __('Authenticator app')])
                ->assertDontSee(__('Two-factor authentication'));
        }
    }

    #[DataProvider('members')]
    public function test_the_modern_hub_row_reports_the_authenticator_app_alone(bool $passkey, bool $totp): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $this->actingAs($this->member($passkey, $totp), 'member');

        $this->get('/member/config')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('form.mfa.enabled', $totp)
            ->where('form.passkeys.count', $passkey ? 1 : 0));
    }

    #[DataProvider('remainders')]
    public function test_removing_the_authenticator_app_says_what_a_password_sign_in_still_asks(bool $passkey, string $text): void
    {
        $member = $this->member($passkey, true);

        config(['openpne.surface_mode' => 'classic_only']);
        $this->actingAs($member, 'member')->get('/member/config?category=mfa')->assertSee(__($text));

        config(['openpne.surface_mode' => 'modern_only']);
        $this->get('/member/config/mfa')->assertInertia(fn (AssertableInertia $page) => $page->where('hasPasskey', $passkey));
    }

    /** @return iterable<string, array{bool, string}> */
    public static function remainders(): iterable
    {
        yield 'a passkey remains' => [true, 'Signing in with your password will still ask for your passkey. Your recovery codes will stop working.'];
        yield 'nothing remains' => [false, 'Your password alone will sign you in again. Your recovery codes will stop working too.'];
    }

    /** Sentences may say "two-factor authentication"; only the umbrella label, a heading or row of its own, stays out. */
    public function test_no_member_settings_source_uses_the_umbrella_label(): void
    {
        $sources = [
            resource_path('js/pages/member/config.tsx'),
            resource_path('views/member/config.blade.php'),
            app_path('Features/Member/MemberConfigCategory.php'),
            ...glob(resource_path('js/pages/member/config/*.tsx')),
        ];

        foreach ($sources as $path) {
            if (str_ends_with($path, '.test.tsx')) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/[\'"]Two-factor authentication[\'"]/', File::get($path), $path);
        }
    }
}
