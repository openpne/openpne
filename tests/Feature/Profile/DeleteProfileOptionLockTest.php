<?php

namespace Tests\Feature\Profile;

use App\Features\Profile\Actions\DeleteProfileOption;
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
use RuntimeException;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

class DeleteProfileOptionLockTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    private const LOCK_WAIT = 1205;

    private ?string $snapshotIsolation = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        // MariaDB turned it on by default only in 11.6.2, so the lane on an older one sets it.
        $this->snapshotIsolation = DB::selectOne("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")?->Value;
        if ($this->snapshotIsolation !== null) {
            DB::statement('SET SESSION innodb_snapshot_isolation = ON');
        }

        $this->openSecondConnection();
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }
        if ($this->snapshotIsolation !== null) {
            DB::statement("SET SESSION innodb_snapshot_isolation = {$this->snapshotIsolation}");
        }

        parent::tearDown();
    }

    public function test_a_save_choosing_the_option_waits_on_the_option_row(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'checkbox']);
        $option = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);

        $outcome = $this->racedAfter('/^select \* from `profile_options`.*for update$/is', fn () => $this->save($member, $profile, [(string) $option->getKey()]), fn () => app(DeleteProfileOption::class)($option));

        $this->assertStringStartsWith('waited:', (string) $outcome, "the race did not wait ({$outcome})");
        $this->assertStringStartsWith('insert into `member_profiles`', substr((string) $outcome, 7));
        $this->assertSame(0, MemberProfile::query()->count());
    }

    /** @return array<string, array{bool}> */
    public static function replacingSaves(): array
    {
        return [
            'emptied' => [false],
            'another choice' => [true],
        ];
    }

    /** The save commits after the rows to keep were read, so a keep written from that read would stand beside the save's rows. */
    #[DataProvider('replacingSaves')]
    public function test_a_save_replacing_the_rows_after_they_were_read_is_left_as_it_saved(bool $choosesAnother): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'checkbox']);
        $deleted = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $other = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        MemberProfile::query()->create(['member_id' => $member->getKey(), 'profile_id' => $profile->getKey(), 'profile_option_id' => $deleted->getKey(), 'visibility' => Visibility::Friends]);

        $ticked = $choosesAnother ? [(string) $other->getKey()] : [];
        $outcome = $this->racedAfter('/^select `last`\.`id` from `member_profiles` as `last`/i', fn () => $this->save($member, $profile, $ticked), fn () => app(DeleteProfileOption::class)($deleted));

        $this->assertSame('done', $outcome);
        $this->assertSame([[$choosesAnother ? $other->getKey() : null, Visibility::Private]], MemberProfile::query()->orderBy('id')->get()
            ->map(fn (MemberProfile $row): array => [$row->profile_option_id, $row->visibility])->all());
    }

    /** A different member saves after each step, so a delete refused for a replaced row would meet another on its next attempt. */
    public function test_saves_by_other_members_at_every_step_leave_the_delete_one_attempt(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $option = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $members = Member::factory()->count(5)->create()->all();
        foreach ($members as $member) {
            MemberProfile::query()->create(['member_id' => $member->getKey(), 'profile_id' => $profile->getKey(), 'profile_option_id' => $option->getKey(), 'visibility' => Visibility::Friends]);
        }
        $steps = [
            '/^select \* from `profile_options`.*for update$/is',
            '/^select `last`\.`id` from `member_profiles` as `last`/i',
            '/^update `member_profiles` force index/i',
        ];
        $outcomes = [];
        $attempts = 0;
        $racing = false;
        DB::listen(function (QueryExecuted $query) use (&$outcomes, &$attempts, &$racing, $steps, $members, $profile): void {
            if ($racing || $query->connectionName !== DB::getDefaultConnection()) {
                return;
            }
            $attempts += preg_match($steps[0], $query->sql);
            $step = count($outcomes);
            if ($step < count($steps) && preg_match($steps[$step], $query->sql)) {
                $racing = true;
                $outcomes[] = $this->onSecondConnection(fn (): string => $this->race(fn () => $this->save($members[$step], $profile, '')));
                $racing = false;
            }
        });

        app(DeleteProfileOption::class)($option);

        $this->assertSame(1, $attempts);
        if ($this->snapshotIsolation !== null) {
            $this->assertSame('ON', DB::selectOne("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->Value);
        }
        $this->assertSame(['done', 'done'], array_slice($outcomes, 0, 2));
        $this->assertStringStartsWith('waited:delete from `member_profiles`', (string) ($outcomes[2] ?? null));
        $this->assertSame(
            [[null, Visibility::Private], [null, Visibility::Private], [null, Visibility::Friends], [null, Visibility::Friends], [null, Visibility::Friends]],
            array_map(fn (Member $member): array => MemberProfile::query()->where('member_id', $member->getKey())->get()
                ->map(fn (MemberProfile $row): array => [$row->profile_option_id, $row->visibility])->sole(), $members),
        );
    }

    public function test_snapshot_isolation_comes_back_when_a_listener_throws_after_switching_it_off(): void
    {
        if ($this->snapshotIsolation === null) {
            $this->markTestSkipped('Only MariaDB has innodb_snapshot_isolation.');
        }
        $option = ProfileOption::factory()->create();
        $thrown = false;
        DB::listen(function (QueryExecuted $query) use (&$thrown): void {
            if (! $thrown && $query->sql === 'SET SESSION innodb_snapshot_isolation = OFF') {
                $thrown = true;
                throw new RuntimeException('listener');
            }
        });

        try {
            app(DeleteProfileOption::class)($option);
            $this->fail('The listener did not throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('listener', $e->getMessage());
        }

        $this->assertSame('ON', DB::selectOne("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->Value);
    }

    public function test_a_connection_with_snapshot_isolation_off_is_left_alone(): void
    {
        if ($this->snapshotIsolation === null) {
            $this->markTestSkipped('Only MariaDB has innodb_snapshot_isolation.');
        }
        DB::statement('SET SESSION innodb_snapshot_isolation = OFF');
        $option = ProfileOption::factory()->create();
        $sets = [];
        DB::listen(function (QueryExecuted $query) use (&$sets): void {
            if (str_starts_with($query->sql, 'SET SESSION innodb_snapshot_isolation')) {
                $sets[] = $query->sql;
            }
        });

        app(DeleteProfileOption::class)($option);

        $this->assertModelMissing($option);
        $this->assertSame([], $sets);
        $this->assertSame('OFF', DB::selectOne("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->Value);
    }

    /** On a table this small MySQL rewrites a list of ids by scanning the whole primary key, which locks every row until the delete commits. */
    public function test_a_save_of_a_member_who_never_chose_the_option_does_not_wait_on_the_rewrite(): void
    {
        $text = Profile::factory()->create(['form_type' => 'input']);
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $option = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $bystander = Member::factory()->create();
        MemberProfile::query()->create(['member_id' => $bystander->getKey(), 'profile_id' => $text->getKey(), 'value' => 'before', 'visibility' => Visibility::Private]);
        foreach (Member::factory()->count(120)->create() as $member) {
            MemberProfile::query()->create(['member_id' => $member->getKey(), 'profile_id' => $profile->getKey(), 'profile_option_id' => $option->getKey(), 'visibility' => Visibility::Friends]);
        }

        $outcome = $this->racedAfter('/^update `member_profiles`/i', fn () => app(SaveMemberProfile::class)(Member::findOrFail($bystander->getKey()), new ProfileFormData(
            name: $bystander->name,
            values: [$text->getKey() => 'after'],
            visibilities: [$text->getKey() => Visibility::Private->value],
        )), fn () => app(DeleteProfileOption::class)($option));

        $this->assertSame('done', $outcome);
        $this->assertSame(120, MemberProfile::query()->where('profile_id', $profile->getKey())->whereNull('profile_option_id')->count());
        $this->assertSame('after', MemberProfile::query()->where('member_id', $bystander->getKey())->where('profile_id', $text->getKey())->value('value'));
    }

    /**
     * @param  callable(): void  $race  run on the second connection once the first statement matching $pattern ran
     * @return ?string null when no statement matched, else 'done' | 'waited:<the statement that timed out>'
     */
    private function racedAfter(string $pattern, callable $race, callable $delete): ?string
    {
        $outcome = null;
        DB::listen(function (QueryExecuted $query) use (&$outcome, $pattern, $race): void {
            if ($outcome !== null || $query->connectionName !== DB::getDefaultConnection() || ! preg_match($pattern, $query->sql)) {
                return;
            }
            $outcome = 'running';
            $outcome = $this->onSecondConnection(fn (): string => $this->race($race));
        });

        $delete();

        return $outcome;
    }

    /** @return string 'done' | 'waited:<the statement that timed out>' */
    private function race(callable $race): string
    {
        try {
            $race();

            return 'done';
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== self::LOCK_WAIT) {
                throw $e;
            }

            return 'waited:'.$e->getSql();
        }
    }

    /** @param list<string>|string $ticked */
    private function save(Member $member, Profile $profile, array|string $ticked): void
    {
        app(SaveMemberProfile::class)(Member::findOrFail($member->getKey()), new ProfileFormData(
            name: $member->name,
            values: [$profile->getKey() => $ticked],
            visibilities: [$profile->getKey() => Visibility::Private->value],
        ));
    }
}
