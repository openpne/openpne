<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\SessionRevocation;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class SessionRevocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
    }

    private function seedRow(string $id, int $userId, ?string $connection = null): void
    {
        DB::connection($connection)->table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'payload' => base64_encode('{}'),
            'last_activity' => time(),
        ]);
    }

    private function sessionWithId(string $id): Session
    {
        $session = app('session.store');
        $session->setId($id);

        return $session;
    }

    private function revokeLocked(Member $member, ?Session $keep = null): void
    {
        DB::transaction(function () use ($member, $keep): void {
            SessionRevocation::revokeMember(Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail(), $keep);
        });
    }

    private function generationKey(): string
    {
        return Auth::guard('member')->generationKey();
    }

    public function test_revoking_raises_the_generation_and_purges_the_rows_but_the_kept_session(): void
    {
        $member = Member::factory()->create();
        $other = Member::factory()->create();
        [$current, $otherDevice, $someoneElse] = [Str::random(40), Str::random(40), Str::random(40)];
        $this->seedRow($current, (int) $member->getKey());
        $this->seedRow($otherDevice, (int) $member->getKey());
        $this->seedRow($someoneElse, (int) $other->getKey());

        $this->revokeLocked($member, $this->sessionWithId($current));

        $this->assertSame(1, (int) $member->fresh()->session_generation);
        $this->assertSame(0, (int) $other->fresh()->session_generation);
        $this->assertDatabaseHas('sessions', ['id' => $current]);
        $this->assertDatabaseMissing('sessions', ['id' => $otherDevice]);
        $this->assertDatabaseHas('sessions', ['id' => $someoneElse]);
        $this->assertSame(1, session($this->generationKey()));
    }

    public function test_revoking_deletes_the_members_pending_email_change_on_any_driver(): void
    {
        config(['session.driver' => 'file']);
        $member = Member::factory()->create();
        $other = Member::factory()->create();
        foreach ([$member, $other] as $owner) {
            EmailChangeRequest::create([
                'member_id' => $owner->getKey(), 'new_email' => 'pending'.$owner->getKey().'@example.com',
                'token' => hash('sha256', Str::random(40)), 'created_at' => now(),
            ]);
        }

        DB::transaction(function () use ($member, $other): void {
            SessionRevocation::revokeMember(Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail());

            // Before the commit: a delete deferred past it would leave a confirmation a window to take the row.
            $this->assertDatabaseMissing('email_change_requests', ['member_id' => $member->getKey()]);
            $this->assertDatabaseHas('email_change_requests', ['member_id' => $other->getKey()]);
        });
    }

    public function test_off_the_database_driver_the_generation_still_rises_and_no_row_is_touched(): void
    {
        config(['session.driver' => 'file']);
        $member = Member::factory()->create();
        $row = Str::random(40);
        $this->seedRow($row, (int) $member->getKey());

        $this->revokeLocked($member);

        $this->assertSame(1, (int) $member->fresh()->session_generation);
        $this->assertDatabaseHas('sessions', ['id' => $row]);
    }

    public function test_a_rolled_back_revocation_hands_the_kept_session_nothing(): void
    {
        $member = Member::factory()->create();
        $session = $this->sessionWithId(Str::random(40));
        $session->put($this->generationKey(), 0);

        try {
            DB::transaction(function () use ($member, $session): void {
                SessionRevocation::revokeMember(Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail(), $session);

                throw new RuntimeException('A later step failed.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, (int) $member->fresh()->session_generation);
        $this->assertSame(0, $session->get($this->generationKey()));
    }

    /** A second in-memory database, so a delete aimed at the default connection could not reach these rows. */
    private function useSeparateSessionConnection(): void
    {
        config(['database.connections.sessions_elsewhere' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['session.connection' => 'sessions_elsewhere']);
        Schema::connection('sessions_elsewhere')->create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');
        });
    }

    public function test_rows_on_a_separate_session_connection_are_left_to_expire(): void
    {
        $this->useSeparateSessionConnection();
        $member = Member::factory()->create();
        [$before, $since] = [Str::random(40), Str::random(40)];
        $this->seedRow($before, (int) $member->getKey(), 'sessions_elsewhere');

        // A sign-in that lands between the commit and whatever runs after it.
        DB::transaction(function () use ($member, $since): void {
            DB::afterCommit(fn () => $this->seedRow($since, (int) $member->getKey(), 'sessions_elsewhere'));
            SessionRevocation::revokeMember(Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail());
        });

        $this->assertSame(1, (int) $member->fresh()->session_generation);
        $this->assertEqualsCanonicalizing([$before, $since], DB::connection('sessions_elsewhere')->table('sessions')->pluck('id')->all());
    }
}
