<?php

namespace Tests\Feature\Auth;

use App\Features\Auth\SpamTrap;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Notifications\Auth\RegistrationLinkNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The registration email-entry half (OpenPNE 3 opAuthMailAddress/requestRegisterURL): enter an
 * address → a token is mailed → a neutral confirmation. The token-gated form + completion are
 * covered separately once they land.
 */
class RegistrationRequestTest extends TestCase
{
    use RefreshDatabase;

    /** Render the form (arms the spam-trap timing stamp) and let a human-plausible delay pass. */
    private function armForm(): void
    {
        $this->get('/register');
        $this->travel(3)->seconds();
    }

    public function test_email_entry_screen_renders_the_classic_surface_by_default(): void
    {
        $this->get('/register')
            ->assertStatus(200)
            ->assertSee('id="page_opAuthMailAddress_requestRegisterURL"', false)
            ->assertSee('insecure_page', false)
            ->assertSee('name="email"', false);
    }

    public function test_email_entry_screen_renders_the_modern_surface_when_selected(): void
    {
        config()->set('openpne.surface_mode', 'modern_default');

        $this->get('/register')
            ->assertStatus(200)
            ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/register-email'));
    }

    public function test_a_new_email_is_issued_a_token_and_mailed_a_link(): void
    {
        Notification::fake();
        $this->armForm();

        $this->post('/register', ['email' => 'newcomer@example.com'])
            ->assertRedirect(route('register.sent'));

        $this->assertDatabaseHas('registration_tokens', ['email' => 'newcomer@example.com']);
        Notification::assertSentOnDemand(RegistrationLinkNotification::class);
    }

    public function test_an_already_registered_email_is_silently_ignored(): void
    {
        // Enumeration-safety: identical neutral outcome, no token, no mail — stricter than the
        // password-reset flow, which surfaces an unknown address as a validation error.
        Notification::fake();
        $member = Member::factory()->create(['email' => 'taken@example.com']);
        $this->armForm();

        $this->post('/register', ['email' => $member->email])
            ->assertRedirect(route('register.sent'));

        $this->assertDatabaseMissing('registration_tokens', ['email' => $member->email]);
        Notification::assertNothingSent();
    }

    public function test_the_form_is_not_kept_by_a_browser_whose_back_would_send_it_unarmed(): void
    {
        $this->assertStringContainsString('no-store', (string) $this->get('/register')->headers->get('Cache-Control'));
    }

    public function test_the_page_after_a_request_names_the_address_whether_it_is_a_members_or_not(): void
    {
        Notification::fake();
        Member::factory()->create(['email' => 'taken@example.com']);
        $this->armForm();
        $this->followingRedirects()->post('/register', ['email' => 'someone@example.com'])->assertSee('someone@example.com');

        config()->set('openpne.surface_mode', 'modern_default');

        foreach (['newcomer@example.com', 'taken@example.com'] as $email) {
            $this->armForm();
            $this->followingRedirects()->post('/register', ['email' => $email])
                ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/register-sent')->where('email', $email));
        }

        $this->get(route('register.sent'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('email', null));
    }

    public function test_the_email_is_normalized_before_issuing_and_matching(): void
    {
        Notification::fake();
        Member::factory()->create(['email' => 'taken@example.com']);

        // A mixed-case new address is stored lowercased (the timing stamp is one-shot, so arm per submit).
        $this->armForm();
        $this->post('/register', ['email' => 'Newcomer@Example.com'])->assertRedirect(route('register.sent'));
        $this->assertDatabaseHas('registration_tokens', ['email' => 'newcomer@example.com']);

        // A mixed-case existing address still matches the member and is ignored.
        $this->armForm();
        $this->post('/register', ['email' => 'TAKEN@example.com'])->assertRedirect(route('register.sent'));
        $this->assertDatabaseMissing('registration_tokens', ['email' => 'taken@example.com']);
    }

    public function test_an_existing_member_with_a_mixed_case_address_still_matches(): void
    {
        // The no-op must not depend on the stored casing: an upgraded member can be verbatim
        // mixed-case, and a case-sensitive store would otherwise miss it and leak a token + mail.
        Notification::fake();
        Member::factory()->create(['email' => 'Taken@Example.com']);
        $this->armForm();

        $this->post('/register', ['email' => 'taken@example.com'])->assertRedirect(route('register.sent'));

        $this->assertDatabaseCount('registration_tokens', 0);
        Notification::assertNothingSent();
    }

    public function test_only_one_live_token_is_kept_per_email(): void
    {
        // Both submits must reach issuance (the timing stamp is one-shot), so arm before each.
        Notification::fake();

        $this->armForm();
        $this->post('/register', ['email' => 'newcomer@example.com']);
        $this->armForm();
        $this->post('/register', ['email' => 'newcomer@example.com']);

        $this->assertSame(1, RegistrationToken::where('email', 'newcomer@example.com')->count());
    }

    public function test_a_filled_honeypot_is_silently_dropped(): void
    {
        // The honeypot reveals a bot; the submit lands on the same neutral screen but issues nothing.
        Notification::fake();
        $this->armForm();

        $this->post('/register', ['email' => 'bot@example.com', SpamTrap::HONEYPOT => 'http://spam.example'])
            ->assertRedirect(route('register.sent'));

        $this->assertDatabaseCount('registration_tokens', 0);
        Notification::assertNothingSent();
    }

    public function test_a_submission_faster_than_a_human_is_silently_dropped(): void
    {
        // Form opened, but submitted with no delay — too fast to be a person.
        // Frozen: on a stalled runner the two requests can be far enough apart to pass.
        $this->freezeTime();
        Notification::fake();
        $this->get('/register');

        $this->post('/register', ['email' => 'fast@example.com'])->assertRedirect(route('register.sent'));

        $this->assertDatabaseCount('registration_tokens', 0);
        Notification::assertNothingSent();
    }

    public function test_a_post_without_opening_the_form_is_silently_dropped(): void
    {
        // No prior GET, so no timing stamp in the session — a direct script post.
        Notification::fake();

        $this->post('/register', ['email' => 'direct@example.com'])->assertRedirect(route('register.sent'));

        $this->assertDatabaseCount('registration_tokens', 0);
        Notification::assertNothingSent();
    }

    public function test_an_invalid_email_is_rejected(): void
    {
        Notification::fake();

        $this->from('/register')->post('/register', ['email' => 'not-an-email'])
            ->assertRedirect('/register')
            ->assertSessionHasErrors('email');

        $this->assertDatabaseCount('registration_tokens', 0);
        Notification::assertNothingSent();
    }

    public function test_the_entry_endpoint_is_rate_limited(): void
    {
        Notification::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/register', ['email' => 'flood@example.com'])->assertRedirect(route('register.sent'));
        }

        $this->post('/register', ['email' => 'flood@example.com'])->assertStatus(429);
    }

    public function test_a_single_ip_is_capped_across_distinct_addresses(): void
    {
        // The per-email limit gives each address its own bucket; a separate per-IP limit stops one
        // client mailing the link to many different addresses (a registration-mail relay).
        Notification::fake();

        for ($i = 0; $i < 10; $i++) {
            $this->post('/register', ['email' => "user{$i}@example.com"])->assertRedirect(route('register.sent'));
        }

        $this->post('/register', ['email' => 'user10@example.com'])->assertStatus(429);
    }

    public function test_expired_pending_registrations_are_pruned(): void
    {
        RegistrationToken::create(['email' => 'old@example.com', 'token' => 'h1', 'created_at' => now()->subMinutes(2000)]);
        RegistrationToken::create(['email' => 'fresh@example.com', 'token' => 'h2', 'created_at' => now()]);

        $this->artisan('model:prune', ['--model' => [RegistrationToken::class]]);

        $this->assertDatabaseMissing('registration_tokens', ['email' => 'old@example.com']);
        $this->assertDatabaseHas('registration_tokens', ['email' => 'fresh@example.com']);
    }

    public function test_a_registration_requested_again_while_pruning_is_kept(): void
    {
        RegistrationToken::create(['email' => 'old@example.com', 'token' => 'h1', 'created_at' => now()->subMinutes(2000)]);
        $renewed = false;
        DB::beforeExecuting(function (string $sql) use (&$renewed): void {
            if (! $renewed && str_starts_with($sql, 'delete')) {
                $renewed = true;
                RegistrationToken::query()->update(['token' => 'h2', 'created_at' => now()]);
            }
        });

        $this->artisan('model:prune', ['--model' => [RegistrationToken::class]]);

        $this->assertTrue($renewed);
        $this->assertDatabaseHas('registration_tokens', ['token' => 'h2']);
    }
}
