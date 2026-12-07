<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Actions\Fortify\ResetMemberPassword;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\Actions\AllowMemberLogin;
use App\Features\Member\Actions\DisableMemberMfaByAdministrator;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use ArrayObject;
use FilesystemIterator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Passkeys\Passkey;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

class EmailChangeRevocationTest extends TestCase
{
    use RefreshDatabase;

    private const RAW = 'tttttttttttttttttttttttttttttttttttttttt';

    private const CANCEL_RAW = 'cccccccccccccccccccccccccccccccccccccccc';

    /** Each file that calls revokeMember(), or calls a class that does, and the case below that runs it. */
    private const ENTRIES = [
        'app/Actions/Fortify/ResetMemberPassword.php' => 'password-reset',
        'app/Console/Commands/DisableMemberMfaCommand.php' => 'cli-mfa-removal',
        'app/Features/Member/Actions/ChangeMemberPassword.php' => 'password-change',
        'app/Features/Member/Actions/ConfirmEmailChange.php' => 'email-confirm',
        'app/Features/Member/Actions/ConfirmMemberMfa.php' => 'mfa-confirm',
        'app/Features/Member/Actions/DeleteMemberPasskey.php' => 'passkey-delete',
        'app/Features/Member/Actions/DisableMemberMfa.php' => 'mfa-disable',
        'app/Features/Member/Actions/DisableMemberMfaByAdministrator.php' => 'panel-mfa-removal',
        'app/Features/Member/Actions/ForceDisableMemberMfa.php' => 'cli-mfa-removal',
        'app/Features/Member/Actions/RegisterMemberPasskey.php' => 'first-passkey',
        'app/Features/Member/Actions/RejectMemberLogin.php' => 'ban',
        'app/Features/Member/EmailChangeLinkController.php' => 'email-confirm',
        'app/Features/Member/MemberConfigController.php' => 'password-change',
        'app/Features/Member/MemberMfaController.php' => 'mfa-disable',
        'app/Features/Member/MemberPasskeyController.php' => 'passkey-delete',
        'app/Filament/Resources/Members/Tables/MembersTable.php' => 'ban',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Member::factory()->create(); // the primary member, whose login is never rejected
    }

    /** @return array<string, array{string}> */
    public static function revocations(): array
    {
        return [
            'login rejected' => ['ban'],
            'second factors removed from the admin panel' => ['panel-mfa-removal'],
            'second factors removed from the command line' => ['cli-mfa-removal'],
            'authenticator app turned off' => ['mfa-disable'],
            'authenticator app turned on' => ['mfa-confirm'],
            'first passkey registered' => ['first-passkey'],
            'passkey deleted' => ['passkey-delete'],
            'password changed' => ['password-change'],
            'password reset' => ['password-reset'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function entries(): array
    {
        return [...self::revocations(), 'email change confirmed' => ['email-confirm']];
    }

    #[DataProvider('revocations')]
    public function test_a_revocation_leaves_the_pending_link_unusable(string $revocation): void
    {
        $member = $this->prepare($revocation);
        $old = $member->email;
        $this->seedPendingChange($member);

        $this->revoke($revocation, $member);
        $this->asGuest();

        $this->get('/member/config/email/confirm/'.self::RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('This email-change link is no longer valid.'));
        $this->post('/member/config/email/confirm/'.self::RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('This email-change link is no longer valid.'));
        $this->get('/member/config/email/cancel/'.self::CANCEL_RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('This email-change link is no longer valid.'));
        $this->assertSame($old, $member->fresh()->email);
    }

    public function test_lifting_the_ban_does_not_bring_the_link_back(): void
    {
        $member = Member::factory()->create();
        $old = $member->email;
        $this->seedPendingChange($member);

        $administrator = Member::factory()->administrator()->create();
        app(RejectMemberLogin::class)($member, $administrator);
        app(AllowMemberLogin::class)($member->fresh(), $administrator);

        $this->post('/member/config/email/confirm/'.self::RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('This email-change link is no longer valid.'));
        $this->assertSame($old, $member->fresh()->email);
    }

    public function test_a_change_that_ends_no_session_leaves_the_link_usable(): void
    {
        $member = $this->memberWithTwoFactor();
        $this->seedPendingChange($member);

        // Regenerating the recovery codes leaves the factor, and so every session, as it was.
        $this->logInMember($member)->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
            ->assertRedirect();
        $this->asGuest();

        $this->post('/member/config/email/confirm/'.self::RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('Your email address has been changed. Please sign in with your new address.'));
        $this->assertSame('pending@example.com', $member->fresh()->email);
    }

    /** A snapshot opened before the member's lock would hide a change requested since from revokeMember()'s plain check. */
    #[DataProvider('entries')]
    public function test_a_revocation_reads_nothing_without_a_lock_before_it_locks_the_member(string $revocation): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('SQLite compiles no row lock, so a locking read looks like a plain one.');
        }
        $member = $this->prepare($revocation);
        $this->seedPendingChange($member);
        $transactions = $this->recordTransactions();

        $this->revoke($revocation, $member);

        $revoking = array_values(array_filter($transactions->getArrayCopy(), fn (array $statements): bool => collect($statements)
            ->contains(fn (array $statement): bool => preg_match('/^update `members` set `session_generation`/i', $statement[0]) === 1)));
        $this->assertCount(1, $revoking);
        $lock = collect($revoking[0])->search(fn (array $statement): bool => preg_match('/^select .* from `members` where .* for update$/is', $statement[0]) === 1
            && in_array($member->getKey(), $statement[1]));
        $this->assertIsInt($lock, 'the member was not locked in the revoking transaction');
        $plain = collect(array_slice($revoking[0], 0, $lock))
            ->filter(fn (array $statement): bool => preg_match('/^select /i', $statement[0]) === 1 && preg_match('/ for update$| lock in share mode$/i', $statement[0]) !== 1)
            ->pluck(0)->all();
        $this->assertSame([], $plain);
    }

    public function test_every_entry_to_a_revocation_is_run_above(): void
    {
        $direct = $this->appFilesMatching(fn (string $path, string $source): bool => $path !== 'app/Auth/SessionRevocation.php' && str_contains($source, 'revokeMember('));
        $classes = array_map(fn (string $path): string => basename($path, '.php'), $direct);
        $callers = $this->appFilesMatching(fn (string $path, string $source): bool => collect($classes)->contains(fn (string $class): bool => preg_match('/\b'.$class.'(?:::|\s+\$)|new\s+'.$class.'\b/', $source) === 1));

        $found = array_values(array_unique([...$direct, ...$callers]));
        sort($found);
        $this->assertSame(array_keys(self::ENTRIES), $found);
        $this->assertSame([], array_diff(self::ENTRIES, array_merge(...array_values(self::entries()))));
    }

    private function prepare(string $revocation): Member
    {
        return match ($revocation) {
            'panel-mfa-removal', 'cli-mfa-removal', 'mfa-disable' => $this->memberWithTwoFactor(),
            'passkey-delete' => $this->memberWithPasskey(),
            default => Member::factory()->create(),
        };
    }

    private function revoke(string $revocation, Member $member): void
    {
        match ($revocation) {
            'ban' => app(RejectMemberLogin::class)($member, Member::factory()->administrator()->create()),
            'panel-mfa-removal' => app(DisableMemberMfaByAdministrator::class)($member, Member::factory()->administrator()->create()),
            'cli-mfa-removal' => $this->artisan('openpne:member:disable-mfa', ['email' => $member->email])->assertSuccessful(),
            'mfa-disable' => $this->logInMember($member)
                ->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
                ->assertRedirect('/member/config?category=mfa'),
            'mfa-confirm' => $this->confirmAuthenticatorApp($member),
            'first-passkey' => $this->registerPasskey($member),
            'passkey-delete' => $this->logInMember($member)
                ->delete('/member/config/passkeys/'.Passkey::where('user_id', $member->getKey())->value('id'), [
                    'current_password' => 'password', 'recovery_code' => $member->fresh()->recoveryCodes()[0],
                ])
                ->assertRedirect('/member/config?category=passkey'),
            'password-change' => $this->logInMember($member)->post('/member/config/password', [
                'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
                'password' => 'a-fresh-strong-password',
                'password_confirmation' => 'a-fresh-strong-password',
            ])->assertRedirect(route('member.config', ['category' => 'password'])),
            'password-reset' => app(ResetMemberPassword::class)->reset($member, [
                'password' => 'a-fresh-strong-password',
                'password_confirmation' => 'a-fresh-strong-password',
            ]),
            'email-confirm' => $this->post('/member/config/email/confirm/'.self::RAW)->assertRedirect(route('login'))
                ->assertSessionHas('status', __('Your email address has been changed. Please sign in with your new address.')),
        };
    }

    /** @return ArrayObject<int, list<array{string, array<int, mixed>}>> the statements of each transaction opened from here on */
    private function recordTransactions(): ArrayObject
    {
        $base = DB::transactionLevel();
        $transactions = new ArrayObject;
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use ($base, $transactions): void {
            if ($event->connection->transactionLevel() === $base + 1) {
                $transactions[] = [];
            }
        });
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($base, $transactions): void {
            if ($query->connection->transactionLevel() > $base && count($transactions) > 0) {
                $last = count($transactions) - 1;
                $transactions[$last] = [...$transactions[$last], [$query->sql, $query->bindings]];
            }
        });

        return $transactions;
    }

    /**
     * @param  callable(string, string): bool  $matches
     * @return list<string>
     */
    private function appFilesMatching(callable $matches): array
    {
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = 'app/'.substr($file->getPathname(), strlen(base_path('app')) + 1);
            if ($file->getExtension() === 'php' && $matches($path, (string) file_get_contents($file->getPathname()))) {
                $found[] = $path;
            }
        }

        return $found;
    }

    private function seedPendingChange(Member $member): void
    {
        EmailChangeRequest::create([
            'member_id' => $member->getKey(), 'new_email' => 'pending@example.com',
            'token' => hash('sha256', self::RAW), 'cancel_token' => hash('sha256', self::CANCEL_RAW), 'created_at' => now(),
        ]);
    }

    private function asGuest(): void
    {
        $this->flushSession();
        $this->freshRequestState();
    }

    private function memberWithTwoFactor(): Member
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function memberWithPasskey(): Member
    {
        $member = Member::factory()->create();
        $this->registerPasskey($member);
        $this->asGuest();

        return $member->fresh();
    }

    private function currentOtp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->fresh()->two_factor_secret));
    }

    private function confirmAuthenticatorApp(Member $member): void
    {
        $grant = $this->logInMember($member)->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'])
            ->assertCreated()->json('grant');

        $this->post('/member/config/mfa/confirm', ['code' => $this->currentOtp($member), 'reauth_grant' => $grant])
            ->assertRedirect('/member/config?category=recoveryCodes');
    }

    private function registerPasskey(Member $member): void
    {
        $reply = $this->logInMember($member)->postJson('/member/reauth/passkey-add', ['current_password' => 'password'])->assertCreated();

        $this->postJson('/member/config/passkeys', [
            'credential' => FakeAuthenticator::forApp()->attest((array) $reply->json('options')),
            'reauth_grant' => $reply->json('grant'),
        ])->assertOk();
    }
}
