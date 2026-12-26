<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Features\Member\Actions\ForceChangeMemberEmail;
use App\Features\Member\Actions\MemberEmailResult;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Notifications\Member\EmailChangedByOperatorNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use InvalidArgumentException;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class ChangeMemberEmailCommandTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    private const COMMAND = 'openpne:member:change-email';

    private function change(string|int $member, string $email): int
    {
        return Artisan::call(self::COMMAND, ['member' => (string) $member, 'email' => $email]);
    }

    private function storeEmail(Member $member, ?string $email): void
    {
        DB::table('members')->where('id', $member->getKey())->update(['email' => $email]);
    }

    public function test_the_member_gets_back_in_by_a_password_reset_mailed_to_the_new_address(): void
    {
        Notification::fake();
        $member = Member::factory()->create(['email' => 'old@example.com']);

        $this->assertSame(0, $this->change('OLD@example.com', ' New@Example.com '), Artisan::output());
        $this->assertSame('new@example.com', $member->fresh()->email);

        $this->post('/forgot-password', ['email' => 'new@example.com']);
        $token = null;
        Notification::assertSentTo($member->fresh(), ResetPasswordNotification::class, function (ResetPasswordNotification $sent) use (&$token): bool {
            $token = $sent->token;

            return true;
        });
        $this->post('/reset-password', [
            'token' => $token, 'email' => 'new@example.com',
            'password' => 'a-brand-new-passphrase', 'password_confirmation' => 'a-brand-new-passphrase',
        ])->assertSessionHasNoErrors();

        $this->post('/login', ['email' => 'new@example.com', 'password' => 'a-brand-new-passphrase']);
        $this->assertAuthenticatedAs($member->fresh(), 'member');
    }

    public function test_what_was_open_under_the_old_address_ends(): void
    {
        Notification::fake();
        config(['session.driver' => 'database']);
        $member = Member::factory()->create(['email' => 'old@example.com']);
        Password::broker(config('fortify.passwords'))->createToken($member);
        EmailChangeRequest::create([
            'member_id' => $member->getKey(), 'member_session_generation' => 0, 'new_email' => 'pending@example.com',
            'token' => hash('sha256', 'a'), 'cancel_token' => hash('sha256', 'b'), 'created_at' => now(),
        ]);
        DB::table('sessions')->insert(['id' => 'device', 'user_id' => $member->getKey(), 'payload' => '', 'last_activity' => now()->getTimestamp()]);

        $this->assertSame(0, $this->change($member->getKey(), 'new@example.com'));

        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('email_change_requests', 0);
        $this->assertDatabaseMissing('sessions', ['id' => 'device']);
        $this->assertSame(1, (int) $member->fresh()->session_generation);
    }

    public function test_the_old_address_is_told_and_the_log_names_both(): void
    {
        Notification::fake();
        $this->captureSecurityLog();
        $member = Member::factory()->create(['email' => 'old@example.com', 'locale' => 'ja']);

        $this->change($member->getKey(), 'new@example.com');

        Notification::assertSentOnDemand(EmailChangedByOperatorNotification::class, function (EmailChangedByOperatorNotification $sent, array $channels, AnonymousNotifiable $to): bool {
            app()->setLocale('ja');
            $this->assertStringNotContainsString('new@example.com', (string) $sent->toMail($to)->render());

            return $to->routes['mail'] === 'old@example.com' && $sent->locale === 'ja';
        });
        $context = $this->assertOneSecurityEvent('email.changed');
        $this->assertSame(['old@example.com', 'new@example.com', 'cli', (string) $member->getKey()], [$context['old_email'], $context['new_email'], $context['via'], $context['member_id']]);
    }

    public function test_a_notice_that_cannot_be_queued_does_not_undo_or_hide_the_change(): void
    {
        $this->captureSecurityLog();
        $member = Member::factory()->create(['email' => 'old@example.com']);
        Notification::shouldReceive('route')->andThrow(new RuntimeException('queue down'));

        $this->assertSame(0, $this->change($member->getKey(), 'new@example.com'));

        $this->assertSame('new@example.com', $member->fresh()->email);
        $this->assertOneSecurityEvent('email.changed');
    }

    /** @return array<string, array{?string, bool}> the stored address, and whether a notice goes to it: none where it is the same mailbox */
    public static function upgradedAddresses(): array
    {
        return [
            'none' => [null, false],
            'outer whitespace' => [' amy@example.com', false],
            'full-width letters' => ['ａｍｙ@example.com', true],
            'uppercase' => ['AMY@example.com', false],
        ];
    }

    #[DataProvider('upgradedAddresses')]
    public function test_an_address_the_upgrade_carried_over_is_replaced(?string $stored, bool $told): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $this->storeEmail($member, $stored);

        $this->assertSame(0, $this->change($member->getKey(), 'amy@example.com'), Artisan::output());

        $this->assertSame('amy@example.com', $member->fresh()->email);
        Notification::assertSentOnDemandTimes(EmailChangedByOperatorNotification::class, $told ? 1 : 0);
    }

    public function test_it_says_whose_address_changed_and_what_still_stands_in_the_way(): void
    {
        Notification::fake();
        $member = Member::factory()->create(['name' => 'Amy <b>', 'email' => 'old@example.com', 'is_login_rejected' => true]);
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        $this->change($member->getKey(), 'new@example.com');

        $output = Artisan::output();
        $this->assertStringContainsString("Amy <b> (id {$member->getKey()}) is now [new@example.com]; it was [old@example.com]", $output);
        $this->assertStringContainsString('openpne:member:disable-mfa '.escapeshellarg('new@example.com'), $output);
        $this->assertStringContainsString('login is rejected', $output);
        $this->assertTrue($member->fresh()->holdsSecondFactor());
    }

    public function test_the_old_address_shown_is_the_one_replaced_and_not_the_one_first_read(): void
    {
        Notification::fake();
        $member = Member::factory()->create(['email' => 'first@example.com']);
        $this->storeEmail($member, 'second@example.com'); // changed between the read and the lock

        $changed = app(ForceChangeMemberEmail::class)($member, 'new@example.com');

        $this->assertSame('second@example.com', $changed->oldEmail);
    }

    public function test_refusals_change_nothing(): void
    {
        Notification::fake();
        $this->captureSecurityLog();
        $member = Member::factory()->create(['email' => 'amy@example.com']);
        $other = Member::factory()->create();
        $this->storeEmail($other, 'Taken@example.com');
        $ai = Member::factory()->aiAccount($member)->create();
        $leaving = Member::factory()->create(['email' => 'leaving@example.com', 'withdrawal_started_at' => now()]);

        foreach ([
            [999999, 'new@example.com', 'not found'],
            ['ghost@example.com', 'new@example.com', 'not found'],
            [$member->getKey(), 'not-an-address', 'is not an email address'],
            [$member->getKey(), 'たろう@example.com', 'is not an email address'],
            [$member->getKey(), 'taken@example.com', 'Another member already uses'],
            [$ai->getKey(), 'new@example.com', 'is an AI account'],
            [$leaving->getKey(), 'new@example.com', 'is being withdrawn'],
        ] as [$who, $email, $why]) {
            $this->assertSame(1, $this->change($who, $email));
            $this->assertStringContainsString($why, preg_replace('/\s+/', ' ', Artisan::output()));
        }
        $this->assertSame(0, $this->change($member->getKey(), 'amy@example.com'));
        $this->assertStringContainsString('nothing changed', Artisan::output());

        $this->assertSame(['amy@example.com', 'Taken@example.com', null, 'leaving@example.com'], Member::orderBy('id')->pluck('email')->all());
        $this->assertSame(0, (int) $member->fresh()->session_generation);
        Notification::assertNothingSent();
        $this->assertCount(0, $this->securityRecords('email.changed'));
    }

    public function test_an_address_taken_after_the_check_is_refused(): void
    {
        Notification::fake();
        $member = Member::factory()->create(['email' => 'old@example.com']);
        $raced = false;
        Event::listen('eloquent.updating: '.Member::class, function (Member $saving) use (&$raced): void {
            if (! $raced && $saving->isDirty('email')) {
                $raced = true;
                Member::factory()->create(['email' => 'new@example.com']);
            }
        });

        $this->assertSame(MemberEmailResult::AddressInUse, app(ForceChangeMemberEmail::class)($member, 'new@example.com')->result);
        $this->assertSame('old@example.com', $member->fresh()->email);
        Notification::assertNothingSent();
    }

    public function test_the_action_refuses_a_malformed_address_itself(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(ForceChangeMemberEmail::class)(Member::factory()->create(), 'たろう@example.com');
    }
}
