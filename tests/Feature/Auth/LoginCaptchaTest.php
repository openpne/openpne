<?php

namespace Tests\Feature\Auth;

use AltchaOrg\Altcha\Algorithm\Pbkdf2;
use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\Challenge;
use AltchaOrg\Altcha\ChallengeParameters;
use AltchaOrg\Altcha\Payload;
use AltchaOrg\Altcha\SolveChallengeOptions;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CAPTCHA is off in the test baseline, so setUp turns it on with a cheap proof-of-work and a low
 * threshold. The widget's browser-side solving is reproduced with the library itself, in the
 * serialization the widget posts.
 */
class LoginCaptchaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSnsSetting(SnsSettingKey::CaptchaEnabled, true);
        config()->set('openpne.captcha.altcha.cost', 100); // keep the proof-of-work cheap in tests
        config()->set('openpne.login.captcha_after_failures', 2);
    }

    public function test_login_needs_no_captcha_below_the_threshold(): void
    {
        $member = Member::factory()->create();

        $this->get('/login')->assertDontSee('altcha-widget', false);
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($member);
    }

    public function test_repeated_failures_require_a_captcha(): void
    {
        $member = Member::factory()->create();
        $this->failLogin($member, 2);

        // The form now carries the widget, and a submit without a solution is rejected — even with the
        // right password, since the challenge is checked before the credentials.
        $this->get('/login')->assertSee('altcha-widget', false);
        $this->from('/login')->post('/login', ['email' => $member->email, 'password' => 'password'])
            ->assertSessionHasErrors('altcha');
        $this->assertGuest();
    }

    public function test_a_valid_captcha_lets_a_correct_password_through(): void
    {
        $member = Member::factory()->create();
        $this->failLogin($member, 2);

        $this->post('/login', ['email' => $member->email, 'password' => 'password', 'altcha' => $this->solvedPayload()])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($member);
    }

    public function test_a_successful_login_takes_off_the_failures_for_its_own_account(): void
    {
        $member = Member::factory()->create();
        $this->failLogin($member, 2);

        $this->post('/login', ['email' => $member->email, 'password' => 'password', 'altcha' => $this->solvedPayload()]);
        $this->post('/logout');

        $this->get('/login')->assertDontSee('altcha-widget', false);
    }

    public function test_a_successful_login_leaves_the_failures_for_other_accounts(): void
    {
        [$member, $other] = Member::factory()->count(2)->create();
        $this->failLogin($other, 1);
        $this->failLogin($member, 1);

        $this->post('/login', ['email' => $member->email, 'password' => 'password', 'altcha' => $this->solvedPayload()]);
        $this->post('/logout');
        $this->get('/login')->assertDontSee('altcha-widget', false);

        $this->failLogin($other, 1);
        $this->get('/login')->assertSee('altcha-widget', false);
    }

    public function test_the_failures_are_dropped_when_the_window_ends(): void
    {
        $this->failLogin(Member::factory()->create(), 2);

        $this->travel(config('openpne.login.failure_window_minutes'))->minutes();

        $this->get('/login')->assertDontSee('altcha-widget', false);
    }

    public function test_failures_for_an_account_do_not_outlive_the_window_they_were_counted_in(): void
    {
        config()->set('openpne.login.captcha_after_failures', 4);
        [$member, $other] = Member::factory()->count(2)->create();
        $this->freezeTime();
        $this->failLogin($other, 1);
        $this->travel(config('openpne.login.failure_window_minutes') * 60 - 5)->seconds();
        $this->failLogin($member, 2);
        $this->travel(10)->seconds();
        $this->failLogin($other, 3);

        $this->post('/login', ['email' => $member->email, 'password' => 'password']);
        $this->post('/logout');
        $this->travel(1)->minutes();
        $this->failLogin($other, 1);

        $this->get('/login')->assertSee('altcha-widget', false);
    }

    public function test_a_solved_captcha_still_counts_when_the_window_ends_before_it_is_sent(): void
    {
        config()->set('openpne.login.captcha_after_failures', 5);
        $member = Member::factory()->create();
        $this->freezeTime();
        $this->failLogin($member, 1);
        $this->travel(config('openpne.login.failure_window_minutes') * 60 - 10)->seconds();
        $this->failLogin($member, 4);
        $payload = $this->solvedPayload();
        $this->travel(15)->seconds();
        $this->failLogin($member, 1);

        $this->post('/login', ['email' => $member->email, 'password' => 'password', 'altcha' => $payload])->assertRedirect('/');
        $this->assertAuthenticatedAs($member);
    }

    public function test_addresses_of_one_ipv6_network_share_the_count(): void
    {
        $member = Member::factory()->create();
        foreach (['2001:db8:1:2::1', '2001:db8:1:2:ffff::2'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->failLogin($member, 1);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::3'])->get('/login')->assertSee('altcha-widget', false);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::3'])->get('/login')->assertDontSee('altcha-widget', false);
    }

    public function test_a_solved_captcha_is_not_blocked_by_the_per_minute_login_limit(): void
    {
        // Past both the captcha threshold (2) and the per-minute login limit (5), a correct password
        // with a fresh solved captcha must still get through — the captcha lifts the cap, not a lockout.
        $member = Member::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $data = ['email' => $member->email, 'password' => 'wrong-password'];
            if ($i >= 2) {
                $data['altcha'] = $this->solvedPayload(); // a fresh solve once the captcha is required
            }
            $this->post('/login', $data);
        }

        $this->post('/login', ['email' => $member->email, 'password' => 'password', 'altcha' => $this->solvedPayload()])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($member);
    }

    public function test_a_solved_captcha_has_a_limit_of_its_own(): void
    {
        config()->set('openpne.captcha.altcha.cost', 100);
        $this->freezeTime();
        $member = Member::factory()->create();

        for ($i = 0; $i < 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::'.dechex($i + 1)])
                ->post('/login', ['email' => $member->email, 'password' => 'wrong-password', 'altcha' => $this->solvedPayload()])
                ->assertRedirect();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::ff'])
            ->post('/login', ['email' => $member->email, 'password' => 'wrong-password', 'altcha' => $this->solvedPayload()])
            ->assertTooManyRequests();
    }

    public function test_the_questions_of_one_ipv6_network_share_the_count(): void
    {
        $this->freezeTime();
        for ($i = 1; $i <= 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::'.dechex($i)])->getJson('/altcha/challenge')->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::ff'])->getJson('/altcha/challenge')->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])->getJson('/altcha/challenge')->assertOk();
    }

    public function test_no_captcha_is_required_when_the_feature_is_disabled(): void
    {
        $this->setSnsSetting(SnsSettingKey::CaptchaEnabled, false);
        $member = Member::factory()->create();
        $this->failLogin($member, 2);

        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($member);
    }

    private function failLogin(Member $member, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->post('/login', ['email' => $member->email, 'password' => 'wrong-password']);
        }
    }

    /** A real solution to a freshly-issued challenge, serialized exactly as the widget would post it. */
    private function solvedPayload(): string
    {
        $json = $this->getJson('/altcha/challenge')->json();
        $challenge = new Challenge(ChallengeParameters::fromArray($json['parameters']), $json['signature']);
        $solution = (new Altcha)->solveChallenge(new SolveChallengeOptions(challenge: $challenge, algorithm: new Pbkdf2));

        return (new Payload($challenge, $solution))->toBase64();
    }
}
