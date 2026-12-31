<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Features\Auth\Actions\CompleteRegistration;
use App\Features\Auth\Actions\CreateInviteLink;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\Actions\StopInviteLink;
use App\Features\Auth\RegistrationTokenSource;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Support\SnsSettingKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;
use Throwable;

/** Two connections at once on one invite link: a registration through it holds off a stop and another use. */
class InviteLinkLockTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    private const LOCK_WAIT = 1205;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        $this->openSecondConnection();
        Notification::fake();
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    public function test_a_link_cannot_be_stopped_or_used_in_the_middle_of_a_registration_through_it(): void
    {
        $maker = Member::factory()->create();
        $link = app(CreateInviteLink::class)($maker, 7, 1);
        app(IssueRegistrationToken::class)('first@example.com', RegistrationTokenSource::InviteLink, $maker, link: $link);
        $pending = RegistrationToken::where('email', 'first@example.com')->firstOrFail();

        DB::transaction(function () use ($pending, $link, $maker): void {
            app(CompleteRegistration::class)($pending, ['name' => 'First', 'password' => 'sufficiently-long-pw', 'password_confirmation' => 'sufficiently-long-pw']);

            $this->assertWaits(fn () => app(StopInviteLink::class)($link, $maker));
            $this->assertWaits(fn () => DB::table('invite_links')->where('id', $link->id)->lockForUpdate()->first());
        });

        $this->assertSame(1, $link->fresh()->uses);
        $this->assertDatabaseHas('members', ['email' => 'first@example.com', 'inviter_id' => $maker->id]);
    }

    public function test_a_password_change_waits_for_no_registration_and_still_takes_the_link_back(): void
    {
        $maker = Member::factory()->create();
        $make = static fn (string $token): InviteLink => InviteLink::create(['member_id' => $maker->id, 'token' => $token, 'without_email' => true, 'max_uses' => 1, 'expires_at' => now()->addDay(), 'created_at' => now()]);
        [$used, $free] = [$make('used'), $make('free')];
        $second = DB::connection(self::SECOND);
        $second->beginTransaction();
        $second->table('invite_links')->where('id', $used->id)->lockForUpdate()->first();

        DB::transaction(function () use ($maker, $used, $second): void {
            PasswordHelpers::takeBackGiven($maker->id);
            $this->assertSame([$used->id], InviteLink::admitting()->pluck('id')->all());
            $second->commit();
        });

        $this->assertNull($used->fresh());
        $this->assertNull($free->fresh());
    }

    public function test_a_password_change_does_not_wait_for_a_registration_begun_through_a_link(): void
    {
        $maker = Member::factory()->create();
        $link = InviteLink::create(['member_id' => $maker->id, 'token' => 'link', 'without_email' => true, 'max_uses' => 1, 'expires_at' => now()->addDay(), 'created_at' => now()]);
        $begun = RegistrationToken::create(['email' => 'new@example.com', 'token' => 'begun', 'source' => RegistrationTokenSource::InviteLink, 'inviter_id' => $maker->id, 'invite_link_id' => $link->id, 'created_at' => now()]);
        $second = DB::connection(self::SECOND);
        $second->beginTransaction();
        $second->table('registration_tokens')->where('id', $begun->id)->lockForUpdate()->first();

        DB::transaction(function () use ($maker, $second): void {
            PasswordHelpers::takeBackGiven($maker->id);
            $this->assertFalse(InviteLink::admitting()->exists());
            $second->commit();
        });

        $this->assertNull($link->fresh());
        $this->assertNull($begun->fresh());
    }

    private function assertWaits(callable $write): void
    {
        $error = null;
        try {
            $this->onSecondConnection($write);
        } catch (Throwable $e) {
            for ($error = $e; $error !== null && ! $error instanceof QueryException; $error = $error->getPrevious());
        }

        $this->assertSame(self::LOCK_WAIT, (int) ($error?->errorInfo[1] ?? 0), 'the second connection did not wait');
    }
}
