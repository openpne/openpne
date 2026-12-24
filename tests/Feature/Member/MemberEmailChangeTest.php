<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\Actions\CancelEmailChange;
use App\Features\Member\Actions\ConfirmEmailChange;
use App\Features\Member\Actions\RequestEmailChange;
use App\Http\Middleware\NoStore;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Models\ReauthGrant;
use App\Notifications\Member\EmailChangeConfirmationNotification;
use App\Notifications\Member\EmailChangeNoticeNotification;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class MemberEmailChangeTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    private const NOTHING_TO_CANCEL = 'This link no longer cancels anything: it was already used, was replaced, has expired, or the change is complete. If you can no longer sign in with this address, contact the site administrator.';

    public function test_a_guest_cannot_request_an_email_change(): void
    {
        $this->post('/member/config/email', ['reauth_grant' => str_repeat('a', 40), 'new_email' => 'new@example.com'])
            ->assertRedirect('/login');
    }

    public function test_requesting_an_email_change_stores_a_pending_row_and_mails_both_addresses(): void
    {
        Notification::fake();
        $this->captureSecurityLog();
        $member = Member::factory()->create();
        $old = $member->email;

        $this->actingAs($member)->post('/member/config/email', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange),
            'new_email' => 'new@example.com',
        ])->assertRedirect(route('member.config', ['category' => 'email']));

        // The new address is the subject of an email change, so it is logged (unlike a password).
        $this->assertSame('new@example.com', $this->assertOneSecurityEvent('email.change_requested')['new_email']);

        $this->assertDatabaseHas('email_change_requests', [
            'member_id' => $member->id, 'new_email' => 'new@example.com',
        ]);
        // The login email is not touched until confirmation.
        $this->assertSame($old, $member->fresh()->email);

        // Confirmation to the NEW address, notice to the OLD address (both pinned literals).
        Notification::assertSentOnDemand(
            EmailChangeConfirmationNotification::class,
            fn ($n, $channels, $notifiable): bool => ($notifiable->routes['mail'] ?? null) === 'new@example.com',
        );
        // The old-address notice carries the raw cancel token whose hash is the stored cancel_token.
        $row = EmailChangeRequest::firstWhere('member_id', $member->id);
        $this->assertNotNull($row?->cancel_token);
        Notification::assertSentOnDemand(
            EmailChangeNoticeNotification::class,
            fn (EmailChangeNoticeNotification $n, $channels, $notifiable): bool => ($notifiable->routes['mail'] ?? null) === $old
                && hash('sha256', $n->rawCancelToken) === $row->cancel_token,
        );
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function changesSinceTheDoor(): array
    {
        return [
            'password changed' => [['password' => 'changed-elsewhere']],
            'login rejected' => [['is_login_rejected' => true]],
        ];
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('changesSinceTheDoor')]
    public function test_a_request_that_passed_the_door_before_a_credential_change_stores_nothing(array $change): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        // Lands after auth.session and the reauth let the request in, and before the row is locked.
        $this->app->bind(RequestEmailChange::class, fn () => new class($change) extends RequestEmailChange
        {
            /** @param  array<string, mixed>  $change */
            public function __construct(private readonly array $change) {}

            public function __invoke(Member $member, string $newEmail, Session $session, ?string $grant): void
            {
                $values = $this->change;
                if (isset($values['password'])) {
                    $values['password'] = bcrypt($values['password']);
                }
                Member::whereKey($member->getKey())->update($values);

                parent::__invoke($member, $newEmail, $session, $grant);
            }
        });

        $this->actingAs($member)->post('/member/config/email', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange),
            'new_email' => 'new@example.com',
        ])->assertRedirect(route('login'));

        $this->assertDatabaseCount('email_change_requests', 0);
        $this->assertGuest('member');
        Notification::assertNothingSent();
    }

    public function test_a_grant_issued_after_a_password_change_is_spent(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $this->actingAs($member)->post('/member/config/password', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertRedirect();

        $this->post('/member/config/email', [
            'reauth_grant' => $this->grantFor($member->fresh(), ReauthPurpose::EmailChange),
            'new_email' => 'new@example.com',
        ])->assertRedirect(route('member.config', ['category' => 'email']));

        $this->assertDatabaseHas('email_change_requests', ['member_id' => $member->id, 'new_email' => 'new@example.com']);
    }

    public function test_a_passwordless_member_requests_on_a_grant(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        DB::table('members')->where('id', $member->getKey())->update(['password' => null]);
        $member = $member->fresh();

        $this->actingAs($member);
        $this->post('/member/config/email', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange), 'new_email' => 'new@example.com'])
            ->assertRedirect(route('member.config', ['category' => 'email']));

        $this->assertDatabaseHas('email_change_requests', ['member_id' => $member->id, 'new_email' => 'new@example.com']);
        $this->assertAuthenticatedAs($member, 'member');
        Notification::assertSentOnDemand(EmailChangeNoticeNotification::class);
    }

    public function test_a_passwordless_member_given_a_password_since_the_door_stores_nothing(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        DB::table('members')->where('id', $member->getKey())->update(['password' => null]);
        $member = $member->fresh();
        $this->app->bind(RequestEmailChange::class, fn () => new class extends RequestEmailChange
        {
            public function __invoke(Member $member, string $newEmail, Session $session, ?string $grant): void
            {
                Member::whereKey($member->getKey())->update(['password' => bcrypt('set-elsewhere')]);

                parent::__invoke($member, $newEmail, $session, $grant);
            }
        });

        $this->actingAs($member);
        $this->post('/member/config/email', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange), 'new_email' => 'new@example.com'])->assertRedirect(route('login'));

        $this->assertDatabaseCount('email_change_requests', 0);
        $this->assertGuest('member');
    }

    public function test_the_notice_goes_to_the_address_on_the_locked_row(): void
    {
        Notification::fake();
        $member = Member::factory()->create(['email' => 'before@example.com']);
        // A confirmation committed between the door and the lock moved the address.
        $this->app->bind(RequestEmailChange::class, fn () => new class extends RequestEmailChange
        {
            public function __invoke(Member $member, string $newEmail, Session $session, ?string $grant): void
            {
                Member::whereKey($member->getKey())->update(['email' => 'moved@example.com']);

                parent::__invoke($member, $newEmail, $session, $grant);
            }
        });

        $this->actingAs($member)->post('/member/config/email', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange),
            'new_email' => 'new@example.com',
        ])->assertRedirect(route('member.config', ['category' => 'email']));

        Notification::assertSentOnDemand(
            EmailChangeNoticeNotification::class,
            fn ($n, $channels, $notifiable): bool => ($notifiable->routes['mail'] ?? null) === 'moved@example.com',
        );
    }

    public function test_a_session_holding_the_raw_password_hash_still_requests(): void
    {
        Notification::fake();
        $member = Member::factory()->create();

        $this->actingAs($member)->withSession(['password_hash_member' => (string) $member->getAuthPassword()])
            ->post('/member/config/email', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange), 'new_email' => 'new@example.com'])
            ->assertRedirect(route('member.config', ['category' => 'email']));

        $this->assertDatabaseHas('email_change_requests', ['member_id' => $member->id]);
    }

    public function test_a_wrong_password_issues_no_grant(): void
    {
        $member = Member::factory()->create();

        $this->logInMember($member)->post('/member/reauth/email-change', ['current_password' => 'not-the-password'])
            ->assertSessionHasErrors('current_password');

        $this->assertSame(0, ReauthGrant::count());
        $this->post('/member/config/email', ['new_email' => 'new@example.com'])->assertSessionHasErrors('reauth');
        $this->assertDatabaseMissing('email_change_requests', ['member_id' => $member->id]);
    }

    public function test_requesting_an_email_change_rejects_the_current_address(): void
    {
        $member = Member::factory()->create(['email' => 'me@example.com']);

        $this->actingAs($member)->post('/member/config/email', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange),
            'new_email' => 'ME@example.com', // case-insensitive match to the current address
        ])->assertSessionHasErrors('new_email');

        $this->assertSame(1, ReauthGrant::whereNull('used_at')->whereNull('revoked_at')->count());
        $this->assertDatabaseMissing('email_change_requests', ['member_id' => $member->id]);
    }

    public function test_requesting_an_email_change_rejects_an_in_use_address(): void
    {
        Member::factory()->create(['email' => 'taken@example.com']);
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/email', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange),
            'new_email' => 'TAKEN@example.com', // case-insensitive collision
        ])->assertSessionHasErrors('new_email');

        $this->assertSame(1, ReauthGrant::whereNull('used_at')->whereNull('revoked_at')->count());
        $this->assertDatabaseMissing('email_change_requests', ['member_id' => $member->id]);
    }

    public function test_the_confirm_landing_carries_the_no_referrer_header(): void
    {
        $member = Member::factory()->create();
        $raw = str_repeat('a', 40);
        EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'new@example.com',
            'token' => hash('sha256', $raw), 'created_at' => now(),
        ]);

        $this->get('/member/config/email/confirm/'.$raw)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_the_confirm_form_renders_for_a_valid_token(): void
    {
        $member = Member::factory()->create();
        $raw = str_repeat('a', 40);
        EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'new@example.com',
            'token' => hash('sha256', $raw), 'created_at' => now(),
        ]);

        // Reachable without auth, rendered as a pre-login page in the Classic shell.
        $this->get('/member/config/email/confirm/'.$raw)
            ->assertOk()
            ->assertSee('id="page_member_emailChangeConfirm"', false)
            ->assertSee('class="insecure_page"', false)
            ->assertSee('new@example.com')
            ->assertSee(route('member.config.email.confirm.submit', ['token' => $raw]), false);
        $this->assertSame('new@example.com', EmailChangeRequest::firstWhere('member_id', $member->id)?->new_email);
    }

    public function test_the_confirm_form_uses_the_secure_shell_for_the_logged_in_subject(): void
    {
        // The subject opening their own link while logged in gets the secure shell, matching the
        // logged-in nav/banner the Classic shell renders — so the OpenPNE 3 skin styles a coherent
        // secure_page + member-nav combination, not insecure_page + member nav.
        $member = Member::factory()->create();
        $raw = str_repeat('i', 40);
        EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'new@example.com',
            'token' => hash('sha256', $raw), 'created_at' => now(),
        ]);

        $this->actingAs($member)->get('/member/config/email/confirm/'.$raw)
            ->assertOk()
            ->assertSee('class="secure_page"', false)
            ->assertSee('new@example.com');
    }

    public function test_the_confirm_form_redirects_for_an_invalid_token(): void
    {
        $this->get('/member/config/email/confirm/'.str_repeat('z', 40))->assertRedirect(route('login'));
    }

    public function test_confirming_changes_the_email_and_logs_out(): void
    {
        $member = Member::factory()->create();
        $raw = str_repeat('b', 40);
        EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'changed@example.com',
            'token' => hash('sha256', $raw), 'created_at' => now(),
        ]);
        $this->actingAs($member);

        $this->post('/member/config/email/confirm/'.$raw)->assertRedirect(route('login'));

        $this->assertSame('changed@example.com', $member->fresh()->email);
        $this->assertDatabaseMissing('email_change_requests', ['member_id' => $member->id]);
        $this->get('/member/config')->assertRedirect('/login'); // logged out
    }

    public function test_confirming_rejects_an_invalid_token(): void
    {
        $this->post('/member/config/email/confirm/'.str_repeat('z', 40))->assertRedirect(route('login'));
    }

    public function test_confirming_while_logged_in_as_a_different_member_is_rejected(): void
    {
        // A different logged-in member is turned away, and the pending change, its token and their
        // session all stay intact.
        Member::factory()->create(['id' => 1]);
        $requester = Member::factory()->create();
        $other = Member::factory()->create();
        $raw = str_repeat('h', 40);
        EmailChangeRequest::create([
            'member_id' => $requester->id, 'new_email' => 'a-new@example.com',
            'token' => hash('sha256', $raw), 'created_at' => now(),
        ]);

        // Act as the other member ONCE, then chain the requests on that same session: a wrongful
        // logout/invalidate in the reject path would then surface on the final protected request,
        // rather than being masked by re-authenticating each call.
        $this->actingAs($other);

        $this->post('/member/config/email/confirm/'.$raw)->assertRedirect(route('home'));
        $this->assertNotSame('a-new@example.com', $requester->fresh()->email);
        $this->assertDatabaseHas('email_change_requests', ['member_id' => $requester->id]);

        $this->get('/member/config/email/confirm/'.$raw)->assertRedirect(route('home'));

        $this->get('/member/config')->assertOk();
    }

    public function test_confirming_rejects_an_address_claimed_since_the_request(): void
    {
        $member = Member::factory()->create();
        Member::factory()->create(['email' => 'grabbed@example.com']); // claimed after the request
        $raw = str_repeat('c', 40);
        EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'grabbed@example.com',
            'token' => hash('sha256', $raw), 'created_at' => now(),
        ]);

        $this->actingAs($member)->post('/member/config/email/confirm/'.$raw)->assertRedirect(route('home'));

        $this->assertDatabaseMissing('email_change_requests', ['member_id' => $member->id]); // dead token voided
        $this->assertNotSame('grabbed@example.com', $member->fresh()->email); // unchanged
    }

    public function test_the_openpne3_address_categories_redirect_to_email(): void
    {
        $member = Member::factory()->create();

        foreach (['pcAddress', 'mobileAddress'] as $category) {
            $this->actingAs($member)->get('/member/config?category='.$category)
                ->assertRedirect(route('member.config', ['category' => 'email']));
        }

        config(['openpne.surface_mode' => 'modern_default']);
        foreach (['pcAddress', 'mobileAddress'] as $category) {
            $this->actingAs($member)->get('/member/config?category='.$category)
                ->assertRedirect(route('member.config.email.edit'));
        }
    }

    public function test_a_modern_email_change_request_redirects_to_the_bare_config(): void
    {
        Notification::fake();
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/email', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange),
            'new_email' => 'new@example.com',
        ])->assertRedirect(route('member.config'));

        $this->assertDatabaseHas('email_change_requests', ['member_id' => $member->id, 'new_email' => 'new@example.com']);
    }

    public function test_confirming_an_email_change_purges_other_sessions(): void
    {
        config()->set('session.driver', 'database');
        $member = Member::factory()->create();
        DB::table('sessions')->insert([
            'id' => 'other-device-session', 'user_id' => $member->id,
            'ip_address' => '127.0.0.1', 'user_agent' => 'agent', 'payload' => 'x', 'last_activity' => 1700000000,
        ]);
        $raw = str_repeat('f', 40);
        EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'confirmed@example.com',
            'token' => hash('sha256', $raw), 'created_at' => now(),
        ]);

        $this->post('/member/config/email/confirm/'.$raw)->assertRedirect(route('login'));

        $fresh = $member->fresh();
        $this->assertSame('confirmed@example.com', $fresh->email);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session']);
    }

    public function test_an_expired_email_change_token_is_rejected(): void
    {
        // pendingEmailChange() rejects a token past its TTL; the confirm path leaves the dead row for
        // the scheduled prune rather than burning it, and members.email is untouched.
        $member = Member::factory()->create();
        $old = $member->email;
        $raw = str_repeat('g', 40);
        $ttl = (int) config('openpne.email_change.token_ttl_minutes');
        EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'expired@example.com',
            'token' => hash('sha256', $raw), 'created_at' => now()->subMinutes($ttl + 1),
        ]);

        $this->get('/member/config/email/confirm/'.$raw)->assertRedirect(route('login'));
        $this->post('/member/config/email/confirm/'.$raw)->assertRedirect(route('login'));

        $this->assertSame($old, $member->fresh()->email);
        $this->assertDatabaseHas('email_change_requests', ['member_id' => $member->id]); // left for prune
    }

    /** @return array{0: Member, 1: string} the member and the raw cancel token of a seeded pending change. */
    private function seedPendingWithCancelToken(string $rawCancel, string $newEmail = 'new@example.com'): array
    {
        $member = Member::factory()->create();
        EmailChangeRequest::create([
            'member_id' => $member->id,
            'new_email' => $newEmail,
            'token' => hash('sha256', str_repeat('c', 40)),
            'cancel_token' => hash('sha256', $rawCancel),
            'created_at' => now(),
        ]);

        return [$member, $rawCancel];
    }

    public function test_the_cancel_form_renders_and_does_not_void_on_the_get(): void
    {
        [$member, $raw] = $this->seedPendingWithCancelToken(str_repeat('a', 40));

        // Reachable without auth; the GET only renders, so a mail scanner / prefetch cannot cancel.
        $this->get('/member/config/email/cancel/'.$raw)
            ->assertOk()
            ->assertSee('id="page_member_emailChangeCancel"', false)
            ->assertSee('class="insecure_page"', false)
            ->assertSee('new@example.com')
            ->assertSee(route('member.config.email.cancel.submit', ['token' => $raw]), false);

        $this->assertDatabaseHas('email_change_requests', ['member_id' => $member->id]);
    }

    public function test_cancelling_voids_the_pending_change(): void
    {
        [$member, $raw] = $this->seedPendingWithCancelToken(str_repeat('b', 40));

        $this->post('/member/config/email/cancel/'.$raw)
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', __('The email-address change has been cancelled.'));

        $this->assertDatabaseMissing('email_change_requests', ['member_id' => $member->id]);
    }

    public function test_a_signed_in_member_is_answered_on_the_home_page_which_shows_the_notice(): void
    {
        [$member, $raw] = $this->seedPendingWithCancelToken(str_repeat('b', 40));
        $this->actingAs($member);

        $this->post('/member/config/email/cancel/'.$raw)->assertRedirect(route('home'));
        $this->get('/')->assertSee(__('The email-address change has been cancelled.'));
        foreach (['cancel' => self::NOTHING_TO_CANCEL, 'confirm' => 'This email-change link is no longer valid.'] as $path => $notice) {
            $this->get("/member/config/email/{$path}/".$raw)->assertRedirect(route('home'))->assertSessionHas('status', __($notice));
        }
    }

    public function test_an_unknown_cancel_token_is_told_there_is_nothing_to_cancel(): void
    {
        $url = '/member/config/email/cancel/'.str_repeat('z', 40);

        $this->post($url)->assertRedirect(route('login'))->assertSessionHas('status', __(self::NOTHING_TO_CANCEL));
        $this->get($url)->assertRedirect(route('login'))->assertSessionHas('status', __(self::NOTHING_TO_CANCEL));
    }

    /** @return array<string, array{bool}> */
    public static function confirmationsBeforeTheCancel(): array
    {
        return ['before the submission' => [false], 'after the submission found the change' => [true]];
    }

    #[DataProvider('confirmationsBeforeTheCancel')]
    public function test_a_cancel_the_confirmation_overtook_does_not_claim_to_have_cancelled(bool $afterTheLookup): void
    {
        [$member, $raw] = $this->seedPendingWithCancelToken(str_repeat('b', 40));
        $this->get('/member/config/email/cancel/'.$raw)->assertOk();
        $confirm = fn () => app(ConfirmEmailChange::class)(EmailChangeRequest::firstWhere('member_id', $member->id));
        if ($afterTheLookup) {
            $this->app->bind(CancelEmailChange::class, fn () => new class($confirm) extends CancelEmailChange
            {
                public function __construct(private readonly \Closure $confirm) {}

                public function __invoke(EmailChangeRequest $pending): bool
                {
                    ($this->confirm)();

                    return parent::__invoke($pending);
                }
            });
        } else {
            $confirm();
        }

        $this->captureSecurityLog();
        $this->post('/member/config/email/cancel/'.$raw)
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', __(self::NOTHING_TO_CANCEL));

        $this->assertSame('new@example.com', $member->fresh()->email);
        $this->assertSame([], $this->securityRecords('email.change_cancelled'));
    }

    public function test_the_landings_are_not_stored_and_the_session_does_not_record_them(): void
    {
        [, $raw] = $this->seedPendingWithCancelToken(str_repeat('b', 40));
        $this->get('/login')->assertOk();

        foreach (['confirm/'.str_repeat('c', 40), 'cancel/'.$raw] as $landing) {
            $this->get('/member/config/email/'.$landing)->assertOk()->assertHeader('Cache-Control', NoStore::HEADER);
            $this->assertSame(url('/login'), session()->previousUrl());
        }
    }

    public function test_an_expired_cancel_token_is_rejected(): void
    {
        $member = Member::factory()->create();
        $raw = str_repeat('e', 40);
        $ttl = (int) config('openpne.email_change.token_ttl_minutes');
        EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'new@example.com',
            'token' => hash('sha256', str_repeat('c', 40)),
            'cancel_token' => hash('sha256', $raw), 'created_at' => now()->subMinutes($ttl + 1),
        ]);

        $this->post('/member/config/email/cancel/'.$raw)->assertRedirect(route('login'));

        $this->assertDatabaseHas('email_change_requests', ['member_id' => $member->id]); // left for prune
    }

    public function test_a_confirm_race_with_a_cancel_does_not_change_the_email(): void
    {
        // A cancel between the controller's load and the action's commit must leave the identifier
        // unflipped.
        $member = Member::factory()->create(['email' => 'old@example.com']);
        $pending = EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'new@example.com',
            'token' => hash('sha256', str_repeat('r', 40)),
            'cancel_token' => hash('sha256', str_repeat('s', 40)), 'created_at' => now(),
        ]);

        // The controller's stale in-memory model; the row is gone by the time the action's transaction runs.
        EmailChangeRequest::whereKey($pending->getKey())->delete();

        $this->assertNull(app(ConfirmEmailChange::class)($pending));
        $this->assertSame('old@example.com', $member->fresh()->email);
    }

    public function test_a_confirm_token_does_not_work_on_the_cancel_route(): void
    {
        // The two tokens are distinct namespaces (separate columns): the confirm token, known to the
        // new-address holder, must not cancel; only the old-address cancel token does.
        $member = Member::factory()->create();
        $confirmRaw = str_repeat('h', 40);
        EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'new@example.com',
            'token' => hash('sha256', $confirmRaw),
            'cancel_token' => hash('sha256', str_repeat('k', 40)), 'created_at' => now(),
        ]);

        $this->post('/member/config/email/cancel/'.$confirmRaw)->assertRedirect(route('login'));

        $this->assertDatabaseHas('email_change_requests', ['member_id' => $member->id]);
    }

    public function test_a_change_requested_again_while_pruning_is_kept(): void
    {
        $member = Member::factory()->create();
        EmailChangeRequest::create([
            'member_id' => $member->getKey(), 'member_session_generation' => 0, 'new_email' => 'old@example.com',
            'token' => 'h1', 'cancel_token' => 'c1', 'created_at' => now()->subYear(),
        ]);
        $renewed = false;
        DB::beforeExecuting(function (string $sql) use (&$renewed): void {
            if (! $renewed && str_starts_with($sql, 'delete')) {
                $renewed = true;
                EmailChangeRequest::query()->update(['token' => 'h2', 'created_at' => now()]);
            }
        });

        $this->artisan('model:prune', ['--model' => [EmailChangeRequest::class]]);

        $this->assertTrue($renewed);
        $this->assertDatabaseHas('email_change_requests', ['token' => 'h2']);
    }
}
