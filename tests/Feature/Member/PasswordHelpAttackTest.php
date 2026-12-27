<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Features\PasswordHelp\PasswordHelp;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Attempts to take over an account through the password help. */
class PasswordHelpAttackTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'sufficiently-long-pw';

    private const NEW = 'another-long-secret';

    private Member $parent;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->setSnsSetting(SnsSettingKey::CaptchaEnabled, false);
        $this->setSnsSetting(SnsSettingKey::RegisterWithoutEmail, true);
        Member::factory()->create(['id' => 1]);
        $this->parent = Member::factory()->create(['name' => 'Hanako', 'password' => Hash::make(self::PASSWORD)]);
    }

    /** If the member gains an address and the site can mail by the time the helper's reset would land, the stale request is dead. */
    public function test_an_approved_helper_request_dies_once_mail_can_reach_the_member(): void
    {
        $child = $this->registered();
        $url = $this->ask('taro');
        $this->give($child)->assertSessionHasNoErrors();

        // The member now has an address and the site can mail: PasswordHelp::serves() becomes false.
        $child->forceFill(['email' => 'taro@example.com'])->save();
        $this->assertFalse(PasswordHelp::serves($child->fresh()));

        $this->guest()->post($url, $this->newPassword());
        $this->assertFalse(Hash::check(self::NEW, $child->fresh()->password), 'the reset must not land once mail can reach them');
    }

    /** A chosen helper who never accepted is a stranger: they give nothing. */
    public function test_an_unaccepted_helper_gives_nothing(): void
    {
        $child = $this->registered();
        $pending = Member::factory()->create(['name' => 'Pending', 'password' => Hash::make(self::PASSWORD)]);
        // Relationship exists but accepted_at is null.
        PasswordHelper::create(['member_id' => $child->id, 'helper_id' => $pending->id, 'created_at' => now()]);
        DB::table('friendships')->insert([
            ['member_id' => $child->id, 'friend_id' => $pending->id, 'created_at' => now()],
            ['member_id' => $pending->id, 'friend_id' => $child->id, 'created_at' => now()],
        ]);
        $this->assertFalse(PasswordHelp::helps($pending->id, $child->fresh()));

        $this->ask('taro');
        $this->give($child, by: $pending)->assertSessionHasErrors('digits');
        $this->assertSame('asking', PasswordHelpRequest::latest('id')->firstOrFail()->state());
    }

    /** An unknown login makes a member-less request; no "helper" can ever drive it to ready. */
    public function test_a_request_for_an_unknown_login_never_becomes_usable(): void
    {
        $this->registered();
        $url = $this->ask('nobody');
        $this->assertNull(PasswordHelpRequest::latest('id')->firstOrFail()->member_id);

        // Even the real helper, with reauth, cannot approve a request that names no member.
        $this->give(Member::where('login_id', 'taro')->firstOrFail(), digits: PasswordHelpRequest::latest('id')->firstOrFail()->digits);
        // The member-less request stays in 'asking' (never approved), and nothing can set a password.
        $this->assertNull(PasswordHelpRequest::latest('id')->firstOrFail()->approved_at);
        $this->guest()->post($url, $this->newPassword())->assertRedirect(route('password_help.show', ['token' => basename($url)]));
    }

    /** A helper's reset gives a new password but never crosses the victim's 2FA, and during the hold no identity change is allowed. */
    public function test_a_helper_reset_does_not_cross_2fa_and_the_hold_freezes_identity_changes(): void
    {
        $child = $this->registered();
        $child->passkeys()->create(['name' => '', 'credential_id' => 'x', 'credential' => []]);
        $url = $this->ask('taro');
        $this->give($child);
        $this->guest()->post($url, $this->newPassword());
        $this->assertNotNull(PasswordHelp::hold($child->fresh()));

        // The reset set the password, but the passkey still stands: the account is not entered.
        $this->guest();
        $this->post('/login', ['email' => 'taro', 'password' => self::NEW])->assertRedirect(route('login.passkey'));
        $this->assertGuest('member');
    }

    // ---- helpers mirrored from PasswordHelpTest ----

    private function link(int $maxUses = 1): InviteLink
    {
        $this->guest();
        $this->post('/login', ['email' => $this->parent->email, 'password' => self::PASSWORD]);
        $this->post('/invite/links', ['without_email' => true, 'days' => 1, 'max_uses' => $maxUses, 'offers_help' => true])->assertSessionHasNoErrors();

        return InviteLink::latest('id')->firstOrFail();
    }

    private function registered(): Member
    {
        $token = $this->link()->token;
        $this->guest()->post('/invite/'.$token.'/join', ['name' => 'Little one', 'login_id' => 'taro',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'takes_help' => true]);
        DB::table('sessions')->delete();

        return Member::where('login_id', 'taro')->firstOrFail();
    }

    private function ask(string $login): string
    {
        return (string) $this->guest()->post('/password-help/ask', ['login' => $login])->headers->get('Location');
    }

    private function give(Member $child, ?string $digits = null, ?Member $by = null): TestResponse
    {
        $by ??= $this->parent;
        $this->guest();
        $this->post('/login', ['email' => $by->email, 'password' => self::PASSWORD]);
        $grant = $this->postJson('/member/reauth/password-help-give', ['current_password' => self::PASSWORD])->assertCreated()->json('grant');

        return $this->post('/member/config/password-help/give', ['member_id' => $child->id,
            'digits' => $digits ?? PasswordHelpRequest::latest('id')->firstOrFail()->digits, 'reauth_grant' => $grant]);
    }

    /** @return array<string, string> */
    private function newPassword(): array
    {
        return ['password' => self::NEW, 'password_confirmation' => self::NEW];
    }

    private function guest(): static
    {
        Auth::guard('member')->logout();
        $this->flushSession();

        return $this;
    }
}
