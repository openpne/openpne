<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Features\Auth\Actions\CompleteRegistration;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\RegistrationLinkUnusable;
use App\Features\Auth\RegistrationTokenSource;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Features\Member\Actions\WithdrawMember;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Notifications\Auth\RegistrationLinkNotification;
use App\Support\Housekeeping;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class InviteLinkTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'sufficiently-long-pw';

    private Member $maker;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->setSnsSetting(SnsSettingKey::CaptchaEnabled, false);
        Member::factory()->create(['id' => 1]);
        $this->maker = Member::factory()->create(['name' => 'Alice the maker']);
    }

    public function test_a_member_makes_a_link_with_the_chosen_limits_and_sees_it_on_the_invite_page(): void
    {
        $link = $this->makeLink(days: 30, maxUses: 10);

        $this->assertSame($this->maker->id, $link->member_id);
        $this->assertSame(10, $link->max_uses);
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $link->expires_at->timestamp, 5);
        $this->actingAs($this->maker)->get('/invite')->assertOk()->assertSee($link->url());
        $this->actingAs(Member::factory()->create())->get('/invite')->assertOk()->assertDontSee($link->url());
    }

    public function test_only_the_offered_limits_are_accepted(): void
    {
        $this->actingAs($this->maker)->post('/invite/links', ['days' => 3650, 'max_uses' => 7])
            ->assertSessionHasErrors(['days', 'max_uses']);
        $this->assertDatabaseCount('invite_links', 0);
    }

    public function test_someone_with_the_link_registers_after_proving_their_address(): void
    {
        $link = $this->makeLink();

        $raw = $this->requestMail($link, 'New@Example.com');
        $this->assertDatabaseMissing('members', ['email' => 'new@example.com']);
        $this->get("/register/{$raw}")->assertOk();
        $this->complete($raw)->assertRedirect('/');

        $member = Member::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame($this->maker->id, $member->inviter_id);
        $this->assertSame(1, $link->fresh()->uses);
        $this->assertDatabaseCount('friendships', 0);
    }

    public function test_neither_the_page_nor_the_mail_names_the_maker(): void
    {
        $link = $this->makeLink();

        $this->guest()->get($link->url())->assertOk()->assertDontSee('Alice the maker')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->requestMail($link, 'new@example.com');

        Notification::assertSentOnDemand(RegistrationLinkNotification::class, fn (RegistrationLinkNotification $mail): bool => $mail->inviterName === null);
    }

    public function test_an_address_already_registered_gets_the_same_answer_and_no_mail(): void
    {
        $link = $this->makeLink();
        Member::factory()->create(['email' => 'taken@example.com']);

        $this->submitAddress($link, 'taken@example.com')->assertRedirect(route('invite_link.sent'));

        $this->get(route('invite_link.sent'))->assertOk();
        Notification::assertNothingSent();
    }

    public function test_an_unlimited_link_lets_several_people_in(): void
    {
        $link = $this->makeLink();

        foreach (['a@example.com', 'b@example.com', 'c@example.com'] as $email) {
            $this->complete($this->requestMail($link, $email))->assertRedirect('/');
        }

        $this->assertSame(3, $link->fresh()->uses);
    }

    public function test_the_limit_counts_registrations_and_not_mails(): void
    {
        $link = $this->makeLink(maxUses: 1);
        $first = $this->requestMail($link, 'first@example.com');
        $second = $this->requestMail($link, 'second@example.com');

        $this->complete($second)->assertRedirect('/');

        $this->guest()->get("/register/{$first}")->assertRedirect(route('login'));
        $this->complete($first)->assertRedirect(route('login'));
        $this->guest()->get($link->url())->assertRedirect(route('login'));
        $this->assertDatabaseMissing('members', ['email' => 'first@example.com']);
        $this->assertSame(1, $link->fresh()->uses);
    }

    public function test_a_limit_reached_after_the_form_was_read_still_refuses(): void
    {
        $link = $this->makeLink(maxUses: 1);
        $this->requestMail($link, 'late@example.com');
        $pending = RegistrationToken::where('email', 'late@example.com')->firstOrFail();
        $link->increment('uses');

        try {
            app(CompleteRegistration::class)($pending, $this->form());
            $this->fail('a used-up link let someone in');
        } catch (RegistrationLinkUnusable) {
        }

        $this->assertDatabaseMissing('members', ['email' => 'late@example.com']);
        $this->assertSame(1, $link->fresh()->uses);
    }

    public function test_an_expired_link_opens_nothing_but_a_mail_already_sent_still_works(): void
    {
        $link = $this->makeLink(days: 1);
        $this->travel(23)->hours();
        $this->travel(55)->minutes();
        $raw = $this->requestMail($link, 'justintime@example.com');
        $this->travel(10)->minutes();

        $this->guest()->get($link->url())->assertRedirect(route('login'));
        app(Housekeeping::class)->run();
        $this->complete($raw)->assertRedirect('/');

        $this->assertDatabaseHas('members', ['email' => 'justintime@example.com']);
    }

    public function test_an_expired_link_is_pruned_once_no_mail_from_it_can_be_live(): void
    {
        $link = $this->makeLink(days: 1);
        $this->travelTo($link->expires_at->copy()->addMinutes((int) config('openpne.registration.token_ttl_minutes') + 1));

        app(Housekeeping::class)->run();

        $this->assertModelMissing($link);
    }

    public function test_the_maker_stops_a_link_and_the_mails_sent_through_it(): void
    {
        $link = $this->makeLink();
        $raw = $this->requestMail($link, 'pending@example.com');

        $this->actingAs($this->maker)->post("/invite/links/{$link->id}/delete")->assertRedirect(route('member.invite'));

        $this->guest()->get($link->url())->assertRedirect(route('login'));
        $this->submitAddress($link, 'other@example.com')->assertRedirect(route('login'));
        $this->complete($raw)->assertRedirect(route('login'));
        $this->assertDatabaseMissing('members', ['email' => 'pending@example.com']);
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_asking_through_a_link_keeps_a_personal_invitation_to_the_address(): void
    {
        $bob = Member::factory()->create();
        $this->actingAs($bob)->post('/invite', ['email' => 'friend@example.com']);
        app(IssueRegistrationToken::class)->unmailedLink('boss@example.com', RegistrationTokenSource::AdminRoleInvite);
        $link = $this->makeLink(maxUses: 1);

        $this->submitAddress($link, 'boss@example.com')->assertRedirect(route('invite_link.sent'));
        $this->submitAddress($link, 'friend@example.com')->assertRedirect(route('invite_link.sent'));
        $friend = $this->lastRawToken();
        $this->actingAs($this->maker)->post("/invite/links/{$link->id}/delete");

        $this->assertDatabaseHas('registration_tokens', ['email' => 'boss@example.com', 'source' => 'admin_role_invite', 'invite_link_id' => null]);
        $this->complete($friend)->assertRedirect('/');
        $this->assertDatabaseHas('members', ['email' => 'friend@example.com', 'inviter_id' => $bob->id]);
        $this->assertDatabaseCount('friendships', 2);
    }

    public function test_another_member_cannot_stop_a_link(): void
    {
        $link = $this->makeLink();

        $this->actingAs(Member::factory()->create())->post("/invite/links/{$link->id}/delete");

        $this->assertModelExists($link);
    }

    public function test_a_banned_makers_link_stops_working_mails_included(): void
    {
        $link = $this->makeLink();
        $raw = $this->requestMail($link, 'pending@example.com');

        app(RejectMemberLogin::class)($this->maker, Member::findOrFail(1));

        $this->guest()->get($link->url())->assertRedirect(route('login'));
        $this->complete($raw)->assertRedirect(route('login'));
        $this->assertDatabaseMissing('members', ['email' => 'pending@example.com']);
    }

    public function test_a_withdrawn_makers_link_goes_with_them_and_the_record_of_the_inviter_stays(): void
    {
        $link = $this->makeLink();
        $this->complete($this->requestMail($link, 'joined@example.com'));
        $raw = $this->requestMail($link, 'pending@example.com');
        $makerId = $this->maker->id;

        app(WithdrawMember::class)->start($this->maker);
        $this->guest()->get($link->url())->assertRedirect(route('login'));
        app(WithdrawMember::class)->purge($this->maker);

        $this->assertModelMissing($link);
        $this->complete($raw)->assertRedirect(route('login'));
        $this->assertDatabaseMissing('members', ['email' => 'pending@example.com']);
        $this->assertDatabaseHas('members', ['email' => 'joined@example.com', 'inviter_id' => $makerId]);
    }

    public function test_a_site_where_members_may_not_invite_serves_no_link(): void
    {
        $link = $this->makeLink();
        $raw = $this->requestMail($link, 'pending@example.com');

        foreach (['admin_only', 'closed'] as $mode) {
            $this->setSnsSetting(SnsSettingKey::RegistrationMode, $mode);

            $this->guest()->get($link->url())->assertNotFound();
            $this->submitAddress($link, 'new@example.com')->assertNotFound();
            $this->guest()->get("/register/{$raw}")->assertNotFound();
            $this->actingAs($this->maker)->post('/invite/links', ['days' => 7, 'max_uses' => null])->assertNotFound();
        }
    }

    public function test_a_full_site_pauses_the_link_and_makes_none(): void
    {
        $link = $this->makeLink();
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 1);

        $this->guest()->get($link->url())->assertOk()->assertSee(__('Registration is paused for now.'));
        $this->submitAddress($link, 'new@example.com')->assertRedirect($link->url());
        $this->actingAs($this->maker)->post('/invite/links', ['days' => 7, 'max_uses' => null]);
        // Still listed, so it can be stopped.
        $this->actingAs($this->maker)->get('/invite')->assertOk()->assertSee($link->url());

        $this->assertDatabaseCount('invite_links', 1);
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_a_member_opening_a_link_is_told_what_it_is_for(): void
    {
        $this->actingAs($this->maker)->get($this->makeLink()->url())->assertRedirect(route('home'))->assertSessionHas('status');
    }

    public function test_a_member_invite_by_mail_records_its_inviter_too(): void
    {
        $this->actingAs($this->maker)->post('/invite', ['email' => 'mailed@example.com']);

        $this->complete($this->lastRawToken())->assertRedirect('/');

        $this->assertDatabaseHas('members', ['email' => 'mailed@example.com', 'inviter_id' => $this->maker->id]);
        $this->assertDatabaseCount('friendships', 2);
    }

    public function test_the_same_pages_answer_on_modern(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $link = $this->makeLink(maxUses: 10);

        $this->actingAs($this->maker)->get('/invite')->assertInertia(fn ($page) => $page->component('member/invite')
            ->where('links.0.url', $link->url())->where('links.0.maxUses', 10)->where('links.0.uses', 0));
        $this->guest()->get($link->url())->assertInertia(fn ($page) => $page->component('auth/register-email')->where('action', $link->url()));
    }

    private function makeLink(int $days = 7, ?int $maxUses = null): InviteLink
    {
        $this->actingAs($this->maker)->post('/invite/links', ['days' => $days, 'max_uses' => $maxUses])->assertRedirect(route('member.invite'));

        return InviteLink::orderByDesc('id')->firstOrFail();
    }

    private function guest(): static
    {
        Auth::logout();
        $this->flushSession();

        return $this;
    }

    private function submitAddress(InviteLink $link, string $email)
    {
        $this->guest()->get($link->url());
        $this->travel((int) config('openpne.registration.min_form_seconds') + 1)->seconds();

        return $this->post($link->url(), ['email' => $email]);
    }

    /** The raw token of the registration mail the link sends to $email. */
    private function requestMail(InviteLink $link, string $email): string
    {
        $this->submitAddress($link, $email)->assertRedirect(route('invite_link.sent'));
        $this->assertSame(RegistrationTokenSource::InviteLink, RegistrationToken::where('email', strtolower($email))->firstOrFail()->source);

        return $this->lastRawToken();
    }

    private function lastRawToken(): string
    {
        $raw = null;
        Notification::assertSentOnDemand(RegistrationLinkNotification::class, function (RegistrationLinkNotification $mail) use (&$raw): bool {
            $raw = $mail->rawToken;

            return true;
        });

        return (string) $raw;
    }

    /** @return array<string, string> */
    private function form(): array
    {
        return ['name' => 'Newcomer', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
    }

    private function complete(string $raw)
    {
        return $this->guest()->post("/register/{$raw}", $this->form());
    }
}
