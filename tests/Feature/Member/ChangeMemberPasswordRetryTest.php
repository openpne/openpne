<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Models\Member;
use App\Notifications\Member\PasswordChangedNotification;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PDOException;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

/** Without the wrapping test transaction: Laravel retries only a top-level transaction. */
class ChangeMemberPasswordRetryTest extends TestCase
{
    use CapturesSecurityLog;
    use DatabaseMigrations;

    public function test_a_deadlocked_change_is_retried_and_mails_once(): void
    {
        Notification::fake();
        $this->captureSecurityLog();
        $member = Member::factory()->create();
        $deadlocked = false;
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$deadlocked): void {
            if (! $deadlocked && preg_match('/^delete from [`"]?email_change_requests[`"]?\s/i', $query) === 1) {
                $deadlocked = true;
                throw new QueryException('testing', $query, $bindings, new PDOException('Deadlock found when trying to get lock; try restarting transaction'));
            }
        });

        $this->actingAs($member)->post('/member/config/password', [
            'current_password' => 'password',
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertRedirect();

        $this->assertTrue($deadlocked);
        $this->assertTrue(Hash::check('a-fresh-strong-password', (string) $member->fresh()->password));
        $this->assertOneSecurityEvent('password.changed');
        Notification::assertSentToTimes($member, PasswordChangedNotification::class, 1);
    }
}
