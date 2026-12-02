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

/** Member settings name each factor and never the umbrella term (docs/internals/security.md, "Member passkeys"). */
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

    public function test_no_member_settings_source_names_the_umbrella_term(): void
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
            $this->assertDoesNotMatchRegularExpression('/two[- ]factor/i', File::get($path), $path);
        }
    }
}
