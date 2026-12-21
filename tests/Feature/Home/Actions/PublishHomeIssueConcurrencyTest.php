<?php

declare(strict_types=1);

namespace Tests\Feature\Home\Actions;

use App\Features\Home\Data\HomeIssueDay;
use App\Features\Home\HomeIssueSection;
use App\Models\HomeIssueItem;
use App\Models\Member;
use App\Models\TimelinePost;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class PublishHomeIssueConcurrencyTest extends PublishHomeIssueTestCase
{
    public function test_a_second_run_on_the_same_day_returns_the_issue_and_writes_nothing(): void
    {
        $this->at($this->now()->subHour(), fn (): TimelinePost => TimelinePost::factory()->create());

        $first = $this->publish();
        $this->assertNotNull($first);
        $items = HomeIssueItem::count();

        // A new story arriving between the two runs must not sneak into a published issue.
        $this->at($this->now()->subMinute(), fn (): TimelinePost => TimelinePost::factory()->create());

        $second = $this->publish();

        $this->assertNotNull($second);
        $this->assertTrue($first->is($second));
        $this->assertDatabaseCount('home_issues', 1);
        $this->assertSame($items, HomeIssueItem::count());
    }

    public function test_an_issue_already_in_the_table_is_never_rebuilt(): void
    {
        // Published two hours early by hand, and so already holding the day this run would date to.
        $existing = $this->previousIssue($this->now()->subHours(2), number: 41);
        $this->at($this->now()->subMinutes(30), fn (): TimelinePost => TimelinePost::factory()->create());

        $issue = $this->publish();

        $this->assertNotNull($issue);
        $this->assertTrue($existing->is($issue));
        $this->assertDatabaseCount('home_issue_items', 0);
    }

    /** The day before is published by another writer just before this run locks, as a rebuild that waited ahead of it would. */
    public function test_a_run_that_waited_on_another_writer_plans_from_what_it_wrote(): void
    {
        $author = $this->at($this->now()->subDays(30), fn (): Member => Member::factory()->create());
        $this->previousIssue($this->now()->subDays(3));
        $earlier = $this->at(CarbonImmutable::parse('2026-08-25 12:00:00'), fn (): TimelinePost => TimelinePost::factory()->for($author)->create());
        $story = $this->at(CarbonImmutable::parse('2026-08-26 12:00:00'), fn (): TimelinePost => TimelinePost::factory()->for($author)->create());
        $written = false;
        DB::beforeExecuting(function (string $sql) use (&$written): void {
            if ($written || ! preg_match('/^select max\(["`]number["`]\)/', $sql)) {
                return;
            }
            $written = true;
            $this->assertNotNull($this->publish(window: HomeIssueDay::window(CarbonImmutable::parse('2026-08-25'))));
        });

        $issue = $this->publish();

        $this->assertTrue($written);
        $this->assertNotNull($issue);
        $this->assertSame('2026-08-26 06:00:00', $issue->window_start->toDateTimeString());
        $this->assertSame([$this->ref($story)], $this->refs($issue, HomeIssueSection::Stories));
        $this->assertSame([$this->ref($earlier)], $this->refs($this->action()->publishedOn(CarbonImmutable::parse('2026-08-25')), HomeIssueSection::Stories));
    }

    public function test_an_issue_inserted_underneath_the_run_is_reported_not_duplicated(): void
    {
        $this->at($this->now()->subHour(), fn (): Member => Member::factory()->create());

        $this->raceInARivalIssue();

        $issue = $this->publish();

        $this->assertTrue($this->raced, 'the rival insert has to have interleaved for this test to mean anything');
        $this->assertNotNull($issue);
        $this->assertSame(999, $issue->number);
        $this->assertDatabaseCount('home_issues', 1);
        $this->assertDatabaseCount('home_issue_items', 0);
    }

    public function test_a_write_that_fails_on_anything_but_the_unique_still_reports_the_winner(): void
    {
        $this->at($this->now()->subHour(), fn (): Member => Member::factory()->create());

        $this->concurrencyDetectionOff();
        $this->raceInARivalIssue('SQLSTATE[HY000]: General error: 5 database is locked');

        $issue = $this->publish();

        $this->assertTrue($this->raced, 'the rival insert has to have interleaved for this test to mean anything');
        $this->assertNotNull($issue);
        $this->assertSame(999, $issue->number);
        $this->assertDatabaseCount('home_issues', 1);
        $this->assertDatabaseCount('home_issue_items', 0);
    }

    public function test_a_failed_write_with_no_issue_for_the_day_stays_loud(): void
    {
        $this->at($this->now()->subHour(), fn (): Member => Member::factory()->create());

        $this->concurrencyDetectionOff();
        $this->failTheWrite();

        try {
            $this->publish();
            $this->fail('a failed write was swallowed with no issue to report');
        } catch (QueryException $e) {
            $this->assertStringContainsString('database is locked', $e->getMessage());
        }

        $this->assertDatabaseCount('home_issues', 0);
        $this->assertDatabaseCount('home_issue_items', 0);
    }
}
