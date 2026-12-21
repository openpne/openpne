<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Features\Home\Actions\PublishHomeIssue;
use App\Models\HomeIssue;
use App\Models\Member;
use App\Models\TimelinePost;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

class RebuildHomeIssuesRaceTest extends TestCase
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

    /** The scheduled publish landing between the rebuild's read of what to drop and the drop: before the lock, the drop took the new issue and nothing put it back. */
    public function test_a_publish_during_the_rebuild_waits_for_it_and_then_goes_out(): void
    {
        foreach (['2026-08-24 03:00:00', '2026-08-26 03:00:00', '2026-08-26 12:00:00'] as $at) {
            $this->story(CarbonImmutable::parse($at));
        }
        Carbon::setTestNow('2026-08-27 05:59:00');
        foreach (['2026-08-23', '2026-08-24', '2026-08-25'] as $date) {
            $this->artisan("openpne:publish-home-issue --date={$date}")->assertSuccessful();
        }

        $outcome = null;
        DB::listen(function (QueryExecuted $query) use (&$outcome): void {
            if ($outcome !== null || $query->connectionName !== DB::getDefaultConnection() || ! str_starts_with($query->sql, 'select `issue_date` from `home_issues` where `published_at` >')) {
                return;
            }
            $outcome = 'running';
            Carbon::setTestNow('2026-08-27 06:00:01');
            $outcome = $this->onSecondConnection(fn (): string => $this->race(fn () => app(PublishHomeIssue::class)(CarbonImmutable::now())));
        });

        $this->artisan('openpne:rebuild-home-issues')
            ->expectsOutputToContain('Rebuilt 2026-08-23 – 2026-08-25: 2 issues, 1 blank days.')
            ->assertSuccessful();

        $this->assertSame('waited:select max(`number`) as `aggregate` from `home_issues` for update', $outcome);
        $this->assertSame(['2026-08-23' => 1, '2026-08-25' => 2], $this->numbersByDate());

        $this->assertNotNull(app(PublishHomeIssue::class)(CarbonImmutable::now()));
        $this->assertSame(['2026-08-23' => 1, '2026-08-25' => 2, '2026-08-26' => 3], $this->numbersByDate());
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

    /** @return array<string, int> */
    private function numbersByDate(): array
    {
        return HomeIssue::query()
            ->orderBy('issue_date')
            ->get()
            ->mapWithKeys(fn (HomeIssue $issue): array => [$issue->issue_date->toDateString() => $issue->number])
            ->all();
    }

    /** One story and nothing else: an author from before the window is not also a newcomer. */
    private function story(CarbonImmutable $at): void
    {
        Carbon::setTestNow($at->subDays(30));
        $author = Member::factory()->create();

        Carbon::setTestNow($at);
        TimelinePost::factory()->for($author)->create();
    }
}
