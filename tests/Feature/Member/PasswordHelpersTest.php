<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\MemberSessions;
use App\Auth\PasswordResetLinkUnusable;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\SessionGuard;
use App\Features\Block\Actions\BlockMember;
use App\Features\Friend\Actions\Unfriend;
use App\Features\Member\Actions\AdministratorRoleResult;
use App\Features\Member\Actions\AllowMemberLogin;
use App\Features\Member\Actions\GrantAdministrator;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Features\Notifications\NotificationKindLabel;
use App\Features\PasswordHelp\PasswordHelp;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Features\PasswordHelp\RequestAuthority;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\PasswordCode;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use App\Support\Feature;
use App\Support\Housekeeping;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** docs/internals/security.md, "A helper". */
class PasswordHelpersTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'sufficiently-long-pw';

    private const NEW = 'another-long-secret';

    private const THIRD = 'third-long-secret-pw';

    private Member $taro;

    private Member $hanako;

    protected function setUp(): void
    {
        parent::setUp();
        // The front page lists who joined before the last 06:00, so it may not pass between the members and the page.
        $this->travelTo('2026-08-28 09:00:00');
        config(['session.driver' => 'database']);
        Member::factory()->create(['id' => 1]);
        $this->hanako = Member::factory()->create(['name' => 'Hanako', 'password' => Hash::make(self::PASSWORD)]);
        $this->taro = Member::factory()->create(['name' => 'Taro', 'email' => null, 'login_id' => 'taro', 'password' => Hash::make(self::PASSWORD)]);
        $this->befriend($this->taro, $this->hanako);
    }

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return ['classic' => ['classic'], 'modern' => ['modern']];
    }

    private function useSurface(string $surface): void
    {
        config(['openpne.surface_mode' => $surface.'_only']);
    }

    #[DataProvider('surfaces')]
    public function test_a_friend_is_asked_agrees_and_can_stop(string $surface): void
    {
        $this->useSurface($surface);
        $page = $surface === 'classic' ? '/member/config?category=passwordHelp' : '/member/config/password-help';
        $this->as($this->taro)->get($page)->assertOk()->assertSee('Hanako');
        $add = "/member/config/password-help/helpers/{$this->hanako->id}";

        $this->post($add, ['current_password' => 'wrong'])->assertSessionHasErrors();
        $this->assertDatabaseCount('password_helpers', 0);
        $this->post($add, ['current_password' => self::PASSWORD])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse(PasswordHelpers::has($this->taro), 'nobody helps before they agree');
        $this->assertSame(['helper_asked'], $this->told($this->taro));
        $this->assertSame(['help_wanted'], $this->told($this->hanako));

        $this->as($this->hanako)->get($page)->assertOk()->assertSee('Taro')->assertDontSee('Signs in as');
        $this->post("/member/config/password-help/helping/{$this->taro->id}/accept")->assertRedirect();
        $this->assertTrue(PasswordHelpers::has($this->taro));
        $this->assertSame(['helper_agreed', 'helper_asked'], $this->told($this->taro));
        $this->get($page)->assertOk()->assertSee('taro');

        $this->post("/member/config/password-help/helping/{$this->taro->id}/leave")->assertRedirect();
        $this->assertDatabaseCount('password_helpers', 0);
        $this->assertContains('helper_left', $this->told($this->taro));
    }

    public function test_removing_a_helper_takes_a_check_and_tells_them(): void
    {
        $this->helped();
        $url = "/member/config/password-help/helpers/{$this->hanako->id}/remove";
        $this->as($this->taro)->post($url)->assertSessionHasErrors();
        $this->assertDatabaseCount('password_helpers', 1);
        $this->post($url, ['current_password' => self::PASSWORD])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('password_helpers', 0);
        $this->assertSame(['help_ended'], $this->told($this->hanako));
    }

    public function test_only_a_friend_can_be_asked_and_only_by_one_no_mail_reaches(): void
    {
        $stranger = Member::factory()->create();
        $ai = Member::factory()->aiAccount($this->taro)->create();
        $this->befriend($this->taro, $ai);
        foreach ([$stranger, $ai, $this->taro] as $other) {
            $this->assertFalse(ReauthPurpose::PasswordHelperAdd->admits($this->taro, (string) $other->id));
        }
        $this->assertTrue(ReauthPurpose::PasswordHelperAdd->admits($this->taro, (string) $this->hanako->id));
        // With an address, and for an administrator, whose helper would hold the site.
        $this->assertFalse(ReauthPurpose::PasswordHelperAdd->admits($this->hanako, (string) $this->taro->id));
        $this->taro->forceFill(['admin_granted_at' => now()])->save();
        $this->assertFalse(ReauthPurpose::PasswordHelperAdd->admits($this->taro, (string) $this->hanako->id));
    }

    public function test_friends_of_one_name_are_told_apart(): void
    {
        $other = Member::factory()->create(['name' => 'Hanako']);
        $this->befriend($this->taro, $other);
        $this->assertEqualsCanonicalizing(["Hanako (ID {$this->hanako->id})", "Hanako (ID {$other->id})"], array_column(PasswordHelpers::page($this->taro, classic: false)['candidates'], 'name'));
    }

    #[DataProvider('surfaces')]
    public function test_with_no_device_signed_in_the_word_of_the_helper_is_enough(string $surface): void
    {
        $this->useSurface($surface);
        $this->helped();
        $url = $this->ask('taro');
        $digits = $this->digits();
        $this->guest()->get($url)->assertOk()->assertSee($digits);
        $this->post($url, $this->newPassword());
        $this->assertPasswordIs(self::PASSWORD);

        $this->give($digits === '000000' ? '000001' : '000000')->assertSessionHas('error');
        $this->assertSame('asking', PasswordHelpRequest::sole()->state());
        $this->give($digits)->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->guest()->get($url)->assertOk()->assertSee('taro')->assertDontSee($digits);
        $this->post($url, ['password' => 'x', 'password_confirmation' => 'y'])->assertRedirect($url)->assertSessionHasErrors('password');
        $this->post($url, $this->newPassword())->assertRedirect(route('login'));
        $this->assertPasswordIs(self::NEW);
        $this->post($url, $this->newPassword(self::THIRD));
        $this->assertPasswordIs(self::NEW);
        $this->get($url)->assertOk()->assertDontSee($digits);
    }

    /** The row of a session is gone for a moment while a request moves it to a new id, which is when the word may be given. */
    public function test_a_device_seen_only_after_the_word_was_given_is_still_asked(): void
    {
        $this->helped();
        $url = $this->ask('taro');
        $this->give($this->digits());
        $this->assertSame('ready', PasswordHelpRequest::sole()->state());
        $this->signedInElsewhere($this->taro);
        $this->guest()->post($url, $this->newPassword())->assertRedirect($url);
        $this->assertPasswordIs(self::PASSWORD);
        $this->assertSame('ready', PasswordHelpRequest::sole()->state(), 'the refused save keeps nothing');

        $this->get($url)->assertOk()->assertDontSee('name="password"', false);
        $this->assertSame('waiting', PasswordHelpRequest::sole()->state());
        $this->assertFalse(PasswordHelpers::notice($this->taro)['usable'] ?? null);
        // Said there to be them, it is not held back again.
        $this->as($this->taro)->answer('mine');
        $this->guest()->post($url, $this->newPassword())->assertRedirect(route('login'));
        $this->assertPasswordIs(self::NEW);
    }

    #[DataProvider('surfaces')]
    public function test_a_device_still_signed_in_is_asked_and_can_stop_it(string $surface): void
    {
        $this->useSurface($surface);
        $this->helped();
        $this->signedInElsewhere($this->taro);
        $url = $this->ask('taro');
        $this->give($this->digits());
        $this->assertSame('waiting', PasswordHelpRequest::sole()->state());
        $this->assertContains('help_approved', $this->told($this->taro));
        $this->as($this->taro)->get('/member/search')->assertSee('Hanako');
        $this->guest()->post($url, $this->newPassword());
        $this->assertPasswordIs(self::PASSWORD);

        $this->as($this->taro)->get('/')->assertOk()->assertSee('Hanako');
        $this->answer('stop')->assertSessionHas('status');
        $this->assertSame('stopped', PasswordHelpRequest::sole()->state());
        // Pressed on another tab after that: nothing was stopped or let through by it.
        $this->answer('mine')->assertSessionHas('status', __('This request has already ended.'));

        $this->travel(25)->hours();
        $this->guest()->post($url, $this->newPassword());
        $this->assertPasswordIs(self::PASSWORD);
    }

    public function test_a_device_still_signed_in_can_let_it_through_and_so_does_a_day(): void
    {
        $this->helped();
        foreach (['mine', null] as $answer) {
            $this->taro->refresh()->forceFill(['password' => Hash::make(self::PASSWORD)])->save();
            $this->signedInElsewhere($this->taro);
            $url = $this->ask('taro');
            $this->give($this->digits());
            $answer === null ? $this->travel(25)->hours() : $this->as($this->taro)->answer($answer);
            $this->guest()->post($url, $this->newPassword())->assertRedirect(route('login'));
            $this->assertPasswordIs(self::NEW);
        }
        $this->as($this->taro->fresh(), self::NEW)->answer('stop')->assertSessionHas('error');
    }

    public function test_nobody_but_the_member_answers(): void
    {
        $this->helped();
        $this->signedInElsewhere($this->taro);
        $this->ask('taro');
        $this->give($this->digits());
        $this->as($this->hanako)->answer('mine');
        $this->assertSame('waiting', PasswordHelpRequest::sole()->state());
    }

    public function test_an_approval_ends_with_its_day(): void
    {
        $this->helped();
        $url = $this->ask('taro');
        $this->give($this->digits());
        $this->travel(25)->hours();
        $this->guest()->post($url, $this->newPassword());
        $this->assertPasswordIs(self::PASSWORD);
    }

    public function test_the_digits_end_after_a_quarter_of_an_hour(): void
    {
        $this->helped();
        $url = $this->ask('taro');
        $digits = $this->digits();
        $this->travel(16)->minutes();
        $this->guest()->get($url)->assertDontSee($digits);
        $this->give($digits)->assertSessionHas('error');
        $this->assertNull(PasswordHelpRequest::sole()->approved_at);
    }

    /** @return array<string, array{callable(self): void}> */
    public static function endings(): array
    {
        return [
            'removed' => [fn (self $t) => PasswordHelper::query()->delete()],
            'unfriended by the helper' => [fn (self $t) => app(Unfriend::class)($t->hanako, $t->taro)],
            'blocked by the member' => [fn (self $t) => app(BlockMember::class)($t->taro, $t->hanako)],
            'helper refused at sign-in' => [fn (self $t) => $t->hanako->forceFill(['is_login_rejected' => true])->save()],
            'helper gone' => [fn (self $t) => $t->hanako->delete()],
            'an address was added' => [fn (self $t) => $t->taro->forceFill(['email' => 'taro@example.com'])->save()],
            'became an administrator' => [fn (self $t) => $t->taro->forceFill(['admin_granted_at' => now()])->save()],
        ];
    }

    /** @param  callable(self): void  $end */
    #[DataProvider('endings')]
    public function test_help_that_ended_after_the_word_was_given_sets_nothing(callable $end): void
    {
        $this->helped();
        $url = $this->ask('taro');
        $this->give($this->digits());
        $end($this);
        $this->guest()->get($url)->assertOk()->assertDontSee('name="password"', false);
        $this->post($url, $this->newPassword());
        $this->assertPasswordIs(self::PASSWORD);
    }

    public function test_anyone_else_can_give_no_word(): void
    {
        $this->helped();
        $other = Member::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        PasswordHelper::insert(['member_id' => $this->taro->id, 'helper_id' => $other->id, 'created_at' => now()]);
        $this->ask('taro');
        $this->give($this->digits(), by: $other)->assertRedirect()->assertSessionHas('error');
        $this->assertNull(PasswordHelpRequest::sole()->approved_at);
    }

    public function test_a_proof_by_passkey_is_for_one_member_and_one_number(): void
    {
        $this->assertSame([12, '012345'], ReauthPurpose::helpGiven('12-012345'));
        foreach (['12-12345', '012-012345', '12-0123456', "12-012345\n", '12', '-012345'] as $bad) {
            $this->assertNull(ReauthPurpose::helpGiven($bad), $bad);
        }
    }

    public function test_a_name_with_no_helper_gets_the_same_page_and_leaves_nothing(): void
    {
        $this->useSurface('modern');
        foreach (['nobody', 'taro', (string) $this->hanako->email] as $name) {
            $url = $this->ask($name);
            $this->guest()->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('state', 'asking')->has('digits'));
            $this->travel(16)->minutes();
            $this->get($url)->assertInertia(fn (Assert $page) => $page->where('state', 'over'));
        }
        $this->assertDatabaseCount('password_help_requests', 0);
    }

    public function test_many_requests_leave_room_for_the_members_own(): void
    {
        $this->helped();
        for ($i = 0; $i < 25; $i++) {
            PasswordHelpers::ask($this->taro);
        }
        $this->assertSame(25, PasswordHelpRequest::distinct()->count('digits'), 'a stranger who asks over and over does not use up the requests of the member');
    }

    public function test_after_a_helpers_reset_the_ways_in_stay_and_the_code_takes_the_account_back(): void
    {
        $this->helped();
        $code = PasswordHelp::makeCode($this->taro);
        $this->resetByHelper();

        $taken = $this->taro->fresh();
        foreach ([ReauthPurpose::MfaSetup, ReauthPurpose::PasskeyAdd, ReauthPurpose::EmailChange, ReauthPurpose::Withdrawal, ReauthPurpose::PasswordCode] as $purpose) {
            $this->assertFalse($purpose->admits($taken, null), $purpose->value);
        }
        $this->assertFalse(ReauthPurpose::PasswordHelperAdd->admits($taken, (string) $this->hanako->id));
        $this->assertFalse(ReauthPurpose::PasswordHelperRemove->admits($taken, (string) $this->hanako->id));
        // A password set from inside changes nothing of that.
        $this->as($taken, self::NEW)->changePassword(self::NEW, self::THIRD);
        $this->assertPasswordIs(self::THIRD);
        $this->assertNotNull(PasswordHelpers::hold($taken));

        $this->guest()->post('/password-help/code', ['login' => 'taro', 'code' => $code] + $this->newPassword(self::PASSWORD))->assertRedirect(route('password_help.done'));
        $this->assertPasswordIs(self::PASSWORD);
        $this->assertNull(PasswordHelpers::hold($taken));
        $this->assertDatabaseCount('password_helpers', 0);
        $this->assertNull(PasswordCode::sole()->expires_at);
    }

    public function test_after_the_hold_the_old_code_ends_and_the_ways_in_open_again(): void
    {
        $this->helped();
        $code = PasswordHelp::makeCode($this->taro);
        $this->resetByHelper();
        $this->travel(8)->days();
        $this->guest()->post('/password-help/code', ['login' => 'taro', 'code' => $code] + $this->newPassword(self::THIRD))->assertSessionHasErrors();
        $this->assertPasswordIs(self::NEW);
        $this->assertTrue(ReauthPurpose::PasswordCode->admits($this->taro->fresh(), null));
        $this->assertDatabaseCount('password_helpers', 1);
    }

    public function test_the_operators_page_ends_the_hold_and_the_help(): void
    {
        $this->helped();
        $this->resetByHelper();
        $this->withoutMockingConsoleOutput()->artisan('openpne:member:password-page', ['member' => 'taro']);
        preg_match('#https?://\S+/password-help/\w+#', Artisan::output(), $url);
        $this->guest()->post($url[0], $this->newPassword(self::THIRD))->assertRedirect();
        $this->assertPasswordIs(self::THIRD);
        $this->assertNull(PasswordHelpers::hold($this->taro->fresh()));
        $this->assertDatabaseCount('password_helpers', 0);
    }

    /** Whoever knew the old password may have chosen the helper. */
    public function test_a_password_set_by_the_members_own_ways_ends_the_help(): void
    {
        $this->helped();
        $this->as($this->taro)->changePassword(self::PASSWORD, self::NEW);
        $this->assertDatabaseCount('password_helpers', 0);
        $this->assertContains('help_ended', $this->told($this->hanako));

        $this->helped();
        $this->guest()->post('/password-help/code', ['login' => 'taro', 'code' => PasswordHelp::makeCode($this->taro)] + $this->newPassword(self::THIRD));
        $this->assertPasswordIs(self::THIRD);
        $this->assertDatabaseCount('password_helpers', 0);
    }

    public function test_one_whose_password_a_helper_set_helps_nobody_and_deletes_no_ai_account(): void
    {
        $jiro = Member::factory()->create(['email' => null, 'login_id' => 'jiro']);
        $ai = Member::factory()->aiAccount($this->taro)->create();
        PasswordHelper::insert(['member_id' => $jiro->id, 'helper_id' => $this->taro->id, 'created_at' => now(), 'accepted_at' => now()]);
        $this->assertTrue(ReauthPurpose::PasswordHelpGive->admits($this->taro, "{$jiro->id}-123456"));
        $this->assertTrue(ReauthPurpose::AiAccountDelete->admits($this->taro, (string) $ai->id));
        $this->helped();
        $this->resetByHelper();
        $taken = $this->taro->fresh();
        $this->assertFalse(ReauthPurpose::PasswordHelpGive->admits($taken, "{$jiro->id}-123456"));
        $this->assertFalse(ReauthPurpose::AiAccountDelete->admits($taken, (string) $ai->id));
        $this->assertSame(AdministratorRoleResult::PasswordHeld, app(GrantAdministrator::class)($taken));
        // Mail turned on by the operator, or a mailbox gained some other way, ends none of it.
        $taken->forceFill(['email' => 'taro@example.com'])->save();
        $this->assertFalse(ReauthPurpose::PasskeyAdd->admits($taken, null));
    }

    public function test_classic_says_why_something_is_refused(): void
    {
        $this->useSurface('classic');
        $this->helped();
        $this->resetByHelper();
        $this->as($this->taro->fresh(), self::NEW);
        foreach (['email-change', 'mfa-setup', 'passkey-add', 'password-code'] as $purpose) {
            $this->get("/member/reauth/{$purpose}")->assertRedirect()->assertSessionHas('error');
        }
        $this->get('/member/config?category=withdrawal')->assertOk()->assertDontSee('first member');
        $this->post("/member/config/password-help/helpers/{$this->hanako->id}/remove", ['current_password' => self::NEW])->assertRedirect()->assertSessionHas('error');
    }

    public function test_stopping_one_stops_all_that_were_asked(): void
    {
        $this->helped();
        $this->signedInElsewhere($this->taro);
        foreach ([1, 2] as $_) {
            $this->ask('taro');
            $this->give($this->digits());
        }
        $this->ask('taro');
        $this->as($this->taro)->post('/member/config/password-help/requests/'.PasswordHelpRequest::firstOrFail()->id, ['answer' => 'stop']);
        $this->assertSame(3, PasswordHelpRequest::whereNotNull('stopped_at')->count());
    }

    public function test_help_that_ended_is_no_longer_asked_about(): void
    {
        $this->helped();
        $this->signedInElsewhere($this->taro);
        $this->ask('taro');
        $this->give($this->digits());
        $this->assertSame('asked', PasswordHelpers::notice($this->taro)['kind'] ?? null);
        app(Unfriend::class)($this->hanako, $this->taro);
        $this->assertNull(PasswordHelpers::notice($this->taro));
        $this->as($this->taro)->answer('mine')->assertSessionHas('status', __('This request has already ended.'));
    }

    public function test_a_request_ended_before_it_was_confirmed_goes_on_like_any_other(): void
    {
        $this->useSurface('modern');
        $this->helped();
        $url = $this->ask('taro');
        $this->as($this->taro)->changePassword(self::PASSWORD, self::THIRD);
        $this->guest()->get($url)->assertInertia(fn (Assert $page) => $page->where('state', 'asking'));
    }

    public function test_where_devices_cannot_be_listed_it_always_waits(): void
    {
        $this->helped();
        $this->ask('taro');
        config(['session.driver' => 'file']);
        PasswordHelpers::approve($this->hanako, $this->taro, $this->digits());
        $this->assertSame('waiting', PasswordHelpRequest::sole()->state());
    }

    public function test_an_approval_is_spent_once_even_when_it_was_read_twice(): void
    {
        $this->helped();
        $this->ask('taro');
        $this->give($this->digits());
        $authority = new RequestAuthority(PasswordHelpRequest::sole()->id);
        $authority->spend($this->taro);
        $this->expectException(PasswordResetLinkUnusable::class);
        $authority->spend($this->taro);
    }

    public function test_an_ai_account_or_one_who_is_leaving_does_not_help(): void
    {
        $ai = Member::factory()->aiAccount($this->taro)->create();
        $this->befriend($this->taro, $ai);
        $this->assertFalse(PasswordHelpers::propose($this->taro, $ai));
        $this->helped();
        $this->assertTrue(PasswordHelpers::has($this->taro));
        $this->hanako->forceFill(['withdrawal_started_at' => now()])->save();
        $this->assertFalse(PasswordHelpers::has($this->taro));
    }

    public function test_where_friends_are_off_nobody_new_is_asked(): void
    {
        $this->setSnsSetting(Feature::Friend->settingKey(), false);
        $this->assertSame([], PasswordHelpers::page($this->taro, classic: false)['candidates']);
        $this->assertFalse(ReauthPurpose::PasswordHelperAdd->admits($this->taro, (string) $this->hanako->id));
    }

    public function test_giving_a_word_takes_the_helpers_own_check(): void
    {
        $this->helped();
        $this->ask('taro');
        $url = "/member/config/password-help/give/{$this->taro->id}-{$this->digits()}";
        $this->as($this->hanako)->post($url, ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->post($url)->assertSessionHasErrors();
        $this->assertNull(PasswordHelpRequest::sole()->approved_at);
    }

    /** A whole day from when the device is seen, and an approval that is over stays over. */
    public function test_a_device_that_signs_in_late_has_its_day_and_wakes_nothing(): void
    {
        $this->helped();
        foreach ([23 => 'waiting', 25 => 'over'] as $hours => $state) {
            $url = $this->ask('taro');
            $this->give($this->digits());
            $this->travel($hours)->hours();
            $this->signedInElsewhere($this->taro);
            $this->guest()->get($url)->assertOk();
            $this->assertSame($state, PasswordHelpRequest::latest('id')->firstOrFail()->state());
            $this->travel(23)->hours();
            $this->post($url, $this->newPassword());
            $this->assertPasswordIs(self::PASSWORD);
            DB::table('sessions')->delete();
        }
    }

    /** Of either of the two, and nothing comes back when it is lifted. */
    public function test_a_login_stopped_by_an_administrator_ends_what_was_confirmed(): void
    {
        $this->helped();
        $this->signedInElsewhere($this->taro);
        $administrator = Member::factory()->create();
        foreach ([$this->hanako, $this->taro] as $stopped) {
            $url = $this->ask('taro');
            $this->give($this->digits());
            app(RejectMemberLogin::class)($stopped->fresh(), $administrator);
            app(AllowMemberLogin::class)($stopped->fresh(), $administrator);
            $this->travel(25)->hours();
            $this->guest()->post($url, $this->newPassword());
            $this->assertPasswordIs(self::PASSWORD);
            $this->signedInElsewhere($this->taro);
        }
    }

    /** Whoever was in the helper's account may have given the word. */
    public function test_a_helper_who_changes_their_password_takes_back_what_they_confirmed(): void
    {
        $this->helped();
        $this->signedInElsewhere($this->taro);
        $this->ask('taro');
        $this->give($this->digits());
        $this->as($this->hanako)->changePassword(self::PASSWORD, self::THIRD);
        $this->assertSame('stopped', PasswordHelpRequest::sole()->state());
        $this->assertDatabaseCount('password_helpers', 1);
    }

    public function test_what_was_given_is_taken_back_in_the_transaction_of_the_change(): void
    {
        $this->helped();
        $this->ask('taro');
        PasswordHelpRequest::sole()->update(['helper_id' => $this->hanako->id, 'approved_at' => now(), 'usable_at' => now()->addDay()]);
        InviteLink::create(['member_id' => $this->hanako->id, 'token' => Str::random(24), 'without_email' => true, 'max_uses' => 1, 'expires_at' => now()->addDay(), 'created_at' => now()]);
        $mailed = InviteLink::create(['member_id' => $this->hanako->id, 'token' => Str::random(24), 'expires_at' => now()->addDay(), 'created_at' => now()]);

        DB::transaction(function () use ($mailed): void {
            PasswordHelpers::takeBackGiven($this->hanako->id);

            $this->assertNotNull(PasswordHelpRequest::sole()->stopped_at);
            $this->assertSame([$mailed->id], InviteLink::admitting()->pluck('id')->all());
        });
        $this->assertTrue(InviteLink::sole()->is($mailed));
    }

    public function test_the_login_id_is_shown_to_nobody_before_they_may_see_it(): void
    {
        $this->useSurface('modern');
        $this->helped();
        $url = $this->ask('taro');
        $this->guest()->get($url)->assertInertia(fn (Assert $page) => $page->where('loginName', null));
        PasswordHelper::query()->update(['accepted_at' => null]);
        $this->assertNull(PasswordHelpers::page($this->hanako, classic: false)['helping'][0]['loginName']);
    }

    public function test_an_ended_code_is_not_brought_back_and_a_new_one_works(): void
    {
        $this->helped();
        $old = PasswordHelp::makeCode($this->taro);
        $this->resetByHelper();
        $this->travel(8)->days();
        $this->assertNotNull(PasswordCode::sole()->expires_at);
        $ended = PasswordCode::sole()->expires_at;
        $this->resetByHelper();
        $this->assertTrue($ended->eq(PasswordCode::sole()->expires_at));
        $this->assertFalse(PasswordHelp::hasCode($this->taro));
        PasswordHelp::makeCode($this->taro);
        $this->assertTrue(PasswordHelp::hasCode($this->taro));
        $this->assertNotSame('', $old);
    }

    public function test_a_member_with_a_helper_is_prepared(): void
    {
        $this->assertTrue(PasswordHelp::unprepared($this->taro));
        $before = PasswordHelp::unpreparedMembers();
        $this->helped();
        $this->assertFalse(PasswordHelp::unprepared($this->taro));
        $this->assertSame($before - 1, PasswordHelp::unpreparedMembers());
    }

    #[DataProvider('surfaces')]
    public function test_the_page_of_a_new_password_tells_what_ends_with_the_old_one(string $surface): void
    {
        $this->useSurface($surface);
        $says = fn (): TestResponse => $this->get($surface === 'classic' ? '/member/config?category=password' : '/member/config/password')->assertOk();
        $ends = fn (bool $does) => $surface === 'classic'
            ? $says()->{$does ? 'assertSee' : 'assertDontSee'}('anyone who helps with your password no longer does')
            : $says()->assertInertia(fn (Assert $page) => $page->where('endsPrepared', $does));
        $this->as($this->taro);
        $ends(false);
        $this->helped();
        $ends(true);
        $this->resetByHelper();
        $this->as($this->taro->fresh(), self::NEW);
        $ends(false);
    }

    public function test_the_check_says_why_it_refuses_where_mail_was_turned_on_meanwhile(): void
    {
        $this->helped();
        $this->resetByHelper();
        $this->taro->refresh()->forceFill(['email' => 'taro@example.com'])->save();
        $this->guest()->post('/login', ['email' => 'taro', 'password' => self::NEW]);
        $this->postJson('/member/reauth/email-change', ['current_password' => self::NEW])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->taro->passkeys()->create(['name' => 'key', 'credential_id' => 'abc', 'credential' => []]);
        $this->getJson('/member/reauth/passkey/options?purpose=email-change')->assertUnprocessable()->assertJsonValidationErrors('credential');
    }

    public function test_declining_is_told_as_such(): void
    {
        PasswordHelper::insert(['member_id' => $this->taro->id, 'helper_id' => $this->hanako->id, 'created_at' => now()]);
        $this->as($this->hanako)->post("/member/config/password-help/helping/{$this->taro->id}/leave")->assertSessionHas('status');
        $this->assertSame(['helper_declined'], $this->told($this->taro));
        $this->post("/member/config/password-help/helping/{$this->taro->id}/accept")->assertSessionHas('error');
    }

    public function test_a_changed_password_stops_what_was_asked(): void
    {
        $this->helped();
        $this->signedInElsewhere($this->taro);
        $url = $this->ask('taro');
        $this->give($this->digits());
        $this->as($this->taro)->changePassword(self::PASSWORD, self::THIRD);
        $this->assertPasswordIs(self::THIRD);
        $this->travel(25)->hours();
        $this->guest()->post($url, $this->newPassword());
        $this->assertPasswordIs(self::THIRD);
    }

    public function test_a_reset_keeps_the_second_factor(): void
    {
        $this->helped();
        $this->taro->passkeys()->create(['name' => '', 'credential_id' => 'x', 'credential' => []]);
        $this->resetByHelper();
        $this->guest()->post('/login', ['email' => 'taro', 'password' => self::NEW])->assertRedirect(route('login.passkey'));
        $this->assertGuest('member');
    }

    #[DataProvider('surfaces')]
    public function test_a_person_who_registers_by_a_friends_link_can_ask_for_help_there(string $surface): void
    {
        $this->useSurface($surface);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->setSnsSetting(SnsSettingKey::CaptchaEnabled, false);
        $this->setSnsSetting(SnsSettingKey::RegisterWithoutEmail, true);

        foreach (['one' => [1, true, 1], 'two' => [1, false, 0], 'six' => [10, true, 0]] as $login => [$uses, $ticks, $rows]) {
            $this->as($this->hanako)->post('/invite/links', ['without_email' => true, 'days' => 1, 'max_uses' => $uses])->assertSessionHasNoErrors();
            $link = InviteLink::latest('id')->firstOrFail();
            $this->guest()->get($link->url())->assertOk();
            $this->post("/invite/{$link->token}/join", ['name' => 'New', 'login_id' => $login] + ($ticks ? ['takes_help' => '1'] : []) + $this->newPassword())->assertSessionHasNoErrors();
            $new = Member::where('login_id', $login)->sole();
            $this->assertSame($rows, PasswordHelper::where('member_id', $new->id)->whereNull('accepted_at')->count(), $login);
        }
        // A friend made by a link is told of, since whoever held the phone for a moment may have made the link.
        $this->assertSame(['help_wanted', 'joined_by_link', 'joined_by_link'], $this->told($this->hanako));
        $this->assertStringContainsString('one', NotificationKindLabel::accountSecurity(['reason' => 'joined_by_link', 'name' => 'one']));

        InviteLink::create(['member_id' => $this->taro->id, 'token' => Str::random(24), 'without_email' => true, 'max_uses' => 1, 'expires_at' => now()->addDay(), 'created_at' => now()]);
        InviteLink::create(['member_id' => $this->hanako->id, 'token' => Str::random(24), 'expires_at' => now()->addDay(), 'created_at' => now()]);
        $this->as($this->hanako)->changePassword(self::PASSWORD, self::THIRD);
        $this->assertSame([[$this->taro->id, true], [$this->hanako->id, false]], InviteLink::orderBy('id')->get()->map(fn (InviteLink $link): array => [$link->member_id, $link->without_email])->all());
    }

    public function test_no_help_is_offered_where_friends_are_off(): void
    {
        $this->useSurface('modern');
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->setSnsSetting(SnsSettingKey::RegisterWithoutEmail, true);
        $this->as($this->hanako)->post('/invite/links', ['without_email' => true, 'days' => 1, 'max_uses' => 1]);
        $this->setSnsSetting(Feature::Friend->settingKey(), false);
        $this->guest()->get(InviteLink::sole()->url())->assertInertia(fn (Assert $page) => $page->where('mayAskHelp', false));
    }

    #[DataProvider('surfaces')]
    public function test_the_member_is_told_on_the_page_they_open(string $surface): void
    {
        $this->useSurface($surface);
        $this->helped();
        $this->as($this->taro)->get('/')->assertOk()->assertDontSee('Hanako');
        $this->resetByHelper();
        $this->as($this->taro->fresh(), self::NEW)->get('/')->assertOk()->assertSee('Hanako');
        $this->travel(8)->days();
        $this->as($this->taro->fresh(), self::NEW)->get('/')->assertOk()->assertDontSee('Hanako');
    }

    public function test_classic_takes_the_number_as_it_was_typed(): void
    {
        $this->helped();
        $this->ask('taro');
        $typed = mb_convert_kana(substr($this->digits(), 0, 3).' '.substr($this->digits(), 3), 'AS');
        $this->as($this->hanako)->get('/member/config/password-help/give?'.http_build_query(['member' => $this->taro->id, 'digits' => $typed]))
            ->assertRedirect(route('member.reauth.show', ['purpose' => 'password-help-give', 'subject' => "{$this->taro->id}-{$this->digits()}"]));
        $this->get('/member/config/password-help/give?member=1&digits=12')->assertSessionHas('error');
        $this->get('/member/config/password-help/give?member[]=1&digits[]=12')->assertSessionHas('error');
    }

    public function test_every_notice_has_words_and_leads_to_the_settings(): void
    {
        foreach (['helper_asked', 'helper_agreed', 'helper_left', 'help_wanted', 'help_ended', 'help_approved', 'help_approved_at_once', 'helper_declined'] as $reason) {
            $this->assertStringContainsString('Hanako', NotificationKindLabel::accountSecurity(['reason' => $reason, 'name' => 'Hanako']));
            $this->assertTrue(PasswordHelpers::isAbout($reason));
        }
        $this->helped();
        PasswordHelpers::tell($this->hanako, 'help_wanted', $this->taro);
        PasswordHelpers::tell($this->hanako, 'help_wanted', $this->taro);
        $this->assertSame(['help_wanted'], $this->told($this->hanako));
    }

    public function test_old_requests_are_deleted(): void
    {
        $this->helped();
        $this->ask('taro');
        $this->travel(9)->days();
        $this->ask('taro');
        $this->travel(3)->days();
        app(Housekeeping::class)->run();
        $this->assertDatabaseCount('password_help_requests', 1);
    }

    private function befriend(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->id, 'friend_id' => $b->id, 'created_at' => now()],
            ['member_id' => $b->id, 'friend_id' => $a->id, 'created_at' => now()],
        ]);
    }

    private function helped(): void
    {
        PasswordHelper::insert(['member_id' => $this->taro->id, 'helper_id' => $this->hanako->id, 'created_at' => now(), 'accepted_at' => now()]);
    }

    private function resetByHelper(): void
    {
        DB::table('sessions')->delete();
        $url = $this->ask('taro');
        $this->give($this->digits());
        $this->guest()->post($url, $this->newPassword())->assertRedirect(route('login'));
        $this->assertPasswordIs(self::NEW);
        $this->assertNotNull(PasswordHelpers::hold($this->taro->fresh()));
    }

    /** @return list<string> the reasons, by name */
    private function told(Member $member): array
    {
        return $member->notifications()->get()->map(fn ($row): string => (string) ($row->data['reason'] ?? ''))->reject('new_login')->sort()->values()->all();
    }

    /** A row as another browser leaves it: the test client keeps no second one. */
    private function signedInElsewhere(Member $member): void
    {
        $guard = Auth::guard('member');
        assert($guard instanceof SessionGuard);
        $member->refresh();
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $member->id, 'last_activity' => now()->getTimestamp(),
            'payload' => base64_encode((string) json_encode([$guard->getName() => $member->id, $guard->generationKey() => (int) $member->session_generation, $guard->signedInAtKey() => now()->getTimestamp()]))]);
        $this->assertNotSame([], MemberSessions::of($member));
    }

    private function ask(string $login): string
    {
        return (string) $this->guest()->post('/password-help/ask', ['login' => $login])->headers->get('Location');
    }

    private function digits(): string
    {
        return PasswordHelpRequest::latest('id')->firstOrFail()->digits;
    }

    private function give(string $digits, ?Member $by = null): TestResponse
    {
        return $this->as($by ?? $this->hanako)->post("/member/config/password-help/give/{$this->taro->id}-{$digits}", ['current_password' => self::PASSWORD]);
    }

    private function changePassword(string $from, string $to): void
    {
        $grant = $this->postJson('/member/reauth/password-change', ['current_password' => $from])->assertCreated()->json('grant');
        $this->post('/member/config/password', ['reauth_grant' => $grant] + $this->newPassword($to))->assertSessionHasNoErrors();
    }

    private function answer(string $answer): TestResponse
    {
        return $this->post('/member/config/password-help/requests/'.PasswordHelpRequest::latest('id')->firstOrFail()->id, ['answer' => $answer]);
    }

    /** @return array<string, string> */
    private function newPassword(string $password = self::NEW): array
    {
        return ['password' => $password, 'password_confirmation' => $password];
    }

    private function assertPasswordIs(string $password): void
    {
        $this->assertTrue(Hash::check($password, (string) $this->taro->fresh()?->password), "the password is not {$password}");
    }

    private function as(Member $member, string $password = self::PASSWORD): static
    {
        $this->guest()->post('/login', ['email' => $member->email ?? $member->login_id, 'password' => $password]);
        $this->assertAuthenticatedAs($member, 'member');

        return $this;
    }

    private function guest(): static
    {
        Auth::guard('member')->logout();
        $this->flushSession();
        Auth::forgetGuards();

        return $this;
    }
}
