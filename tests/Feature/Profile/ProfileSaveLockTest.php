<?php

namespace Tests\Feature\Profile;

use App\Features\AiAccount\Actions\UpdateAiAccountIdentity;
use App\Features\Profile\Actions\SaveMemberProfile;
use App\Features\Profile\Data\ProfileFormData;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Models\ProfileOption;
use App\Support\Visibility;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

/**
 * A race on the same member runs on a second connection once the first save has deleted the field's
 * rows, with the name unchanged, so the members UPDATE that would otherwise queue the two never runs.
 */
class ProfileSaveLockTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    /** @return array<string, array{bool}> */
    public static function racingSaves(): array
    {
        return [
            'empty against empty' => [false],
            'empty against a choice' => [true],
        ];
    }

    #[DataProvider('racingSaves')]
    public function test_a_save_racing_another_on_the_same_member_waits_on_the_member_row(bool $ticks): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'checkbox']);
        $option = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);

        $outcome = null;
        DB::listen(function (QueryExecuted $query) use (&$outcome, $member, $profile, $option, $ticks): void {
            if ($outcome !== null || $query->connectionName !== DB::getDefaultConnection() || ! str_starts_with($query->sql, 'delete from `member_profiles`')) {
                return;
            }
            $outcome = 'running';
            $outcome = $this->raced(fn () => $this->save(Member::findOrFail($member->getKey()), $profile, $ticks ? [(string) $option->getKey()] : [], Visibility::Private));
        });

        $this->save($member, $profile, [], Visibility::Members);

        $this->assertStringStartsWith('waited:', (string) $outcome, "the race did not wait ({$outcome})");
        $this->assertMatchesRegularExpression('/from `members`.*for update/is', substr((string) $outcome, 7));
        $this->assertSame([[null, Visibility::Members]], MemberProfile::query()->where('profile_id', $profile->getKey())->get()
            ->map(fn (MemberProfile $row): array => [$row->profile_option_id, $row->visibility])->all());
    }

    public function test_an_ai_account_save_reads_the_audience_it_hands_back_only_after_the_member_row_lock(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create(['name' => 'Helper']);
        $field = Profile::factory()->preset('self_introduction')->create(['form_type' => 'textarea']);
        MemberProfile::query()->create(['member_id' => $aiAccount->getKey(), 'profile_id' => $field->getKey(), 'value' => 'Old', 'visibility' => Visibility::Private]);

        $outcome = null;
        $readBeforeWaiting = [];
        DB::listen(function (QueryExecuted $query) use (&$outcome, &$readBeforeWaiting, $aiAccount): void {
            if ($query->connectionName === self::SECOND && str_contains($query->sql, '`member_profiles`')) {
                $readBeforeWaiting[] = $query->sql;
            }
            if ($outcome !== null || $query->connectionName !== DB::getDefaultConnection() || ! str_starts_with($query->sql, 'delete from `member_profiles`')) {
                return;
            }
            $outcome = 'running';
            $outcome = $this->raced(fn () => app(UpdateAiAccountIdentity::class)(Member::findOrFail($aiAccount->getKey()), 'Helper', 'New'));
        });

        app(UpdateAiAccountIdentity::class)($aiAccount, 'Helper', '');

        $this->assertStringStartsWith('waited:', (string) $outcome, "the race did not wait ({$outcome})");
        $this->assertSame([], $readBeforeWaiting);
    }

    public function test_a_profile_save_held_up_by_another_members_save_is_retried_with_its_name(): void
    {
        $member = Member::factory()->create(['name' => 'Before']);
        $profile = Profile::factory()->create(['form_type' => 'checkbox']);

        $attempts = $this->heldUpOnceByAnotherMember($profile, fn () => app(SaveMemberProfile::class)($member, new ProfileFormData(
            name: 'After',
            values: [$profile->getKey() => []],
            visibilities: [$profile->getKey() => Visibility::Private->value],
        )));

        $this->assertSame(2, $attempts);
        $this->assertSame(['After', 'After'], [Member::findOrFail($member->getKey())->name, $member->name]);
        $this->assertSame([[null, Visibility::Private]], MemberProfile::query()->where('member_id', $member->getKey())->get()
            ->map(fn (MemberProfile $row): array => [$row->profile_option_id, $row->visibility])->all());
    }

    public function test_an_ai_account_save_held_up_by_another_members_save_is_retried_with_its_name(): void
    {
        $aiAccount = Member::factory()->aiAccount(Member::factory()->create())->create(['name' => 'Before']);
        $field = Profile::factory()->preset('self_introduction')->create(['form_type' => 'textarea']);

        $attempts = $this->heldUpOnceByAnotherMember($field, fn () => app(UpdateAiAccountIdentity::class)($aiAccount, 'After', 'Hello'));

        $this->assertSame(2, $attempts);
        $this->assertSame(['After', 'After'], [Member::findOrFail($aiAccount->getKey())->name, $aiAccount->name]);
        $this->assertSame(['Hello'], MemberProfile::query()->where('member_id', $aiAccount->getKey())->pluck('value')->all());
    }

    /**
     * Another member's delete holds its gap lock until $save's second attempt, so the first attempt
     * fails on the lock wait: the deadlock of two such saves, without needing two threads.
     *
     * @return int the attempts $save made
     */
    private function heldUpOnceByAnotherMember(Profile $profile, callable $save): int
    {
        $other = Member::factory()->create();
        $wait = DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS s')->s;
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $deletes = 0;
        DB::listen(function (QueryExecuted $query) use (&$deletes, $other, $profile): void {
            if ($query->connectionName !== DB::getDefaultConnection() || ! str_starts_with($query->sql, 'delete from `member_profiles`')) {
                return;
            }
            $second = DB::connection(self::SECOND);
            if (++$deletes === 1) {
                $second->beginTransaction();
                $second->table('member_profiles')->where('member_id', $other->getKey())->where('profile_id', $profile->getKey())->delete();
                // Ids start over in each test, so a row an earlier test deleted and MySQL has not purged yet can
                // stand between the two members and split the gap. All gaps are locked, wherever such rows stand.
                $second->table('member_profiles')->lockForUpdate()->get();
            } elseif ($deletes === 2) {
                $second->commit();
            }
        });

        try {
            $save();
        } finally {
            DB::statement("SET SESSION innodb_lock_wait_timeout = {$wait}");
        }

        return $deletes;
    }

    /** @param list<string> $ticked */
    private function save(Member $member, Profile $profile, array $ticked, Visibility $visibility): void
    {
        app(SaveMemberProfile::class)($member, new ProfileFormData(
            name: $member->name,
            values: [$profile->getKey() => $ticked],
            visibilities: [$profile->getKey() => $visibility->value],
        ));
    }

    /** @return string 'done' | 'waited:<the statement that timed out>' */
    private function raced(callable $write): string
    {
        return $this->onSecondConnection(function () use ($write): string {
            try {
                $write();

                return 'done';
            } catch (QueryException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== self::LOCK_WAIT) {
                    throw $e;
                }

                return 'waited:'.$e->getSql();
            }
        });
    }
}
