<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Home\Data\HomeIssueDay;
use App\Features\Home\HomeIssueSection;
use App\Models\Diary;
use App\Models\Group;
use App\Models\HomeIssue;
use App\Models\HomeIssueItem;
use App\Models\Member;
use App\Support\OperatorTextFormat;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class FrontPageToolTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-28 09:00:00');
        config(['openpne.surface_mode' => 'modern_only']);
    }

    public function test_the_newest_issue_reads_with_what_the_member_may_see(): void
    {
        $viewer = Member::factory()->create();
        $newcomer = Member::factory()->create();
        $group = Group::factory()->create();
        $open = Diary::factory()->create(['title' => 'Harvest', 'visibility' => Visibility::Members, 'created_at' => '2026-08-27 12:00:00']);
        $closed = Diary::factory()->create(['visibility' => Visibility::Private]);
        $this->issue('2026-08-25', []);
        $this->issue('2026-08-27', [[HomeIssueSection::Stories, $open], [HomeIssueSection::Stories, $closed], [HomeIssueSection::Newcomers, $newcomer], [HomeIssueSection::NewGroups, $group]]);
        $this->setSnsSetting(SnsSettingKey::HomeNotice, '**Closed** on Monday');

        $page = $this->read($viewer);

        $this->assertSame(['2026-08-27', '2026-08-25', null, true, 'Closed on Monday'], [$page['date'], $page['previousDate'], $page['nextDate'], $page['isCurrent'], $page['notice']]);
        $this->assertSame([['diary', $open->id, 'Harvest']], array_map(fn (array $story): array => [$story['kind'], $story['id'], $story['headline']], $page['stories']));
        $this->assertSame([[$newcomer->id], [$group->id]], [array_column($page['newcomers'], 'memberId'), array_column($page['newGroups'], 'groupId')]);
    }

    public function test_a_notice_written_as_html_reads_as_its_text(): void
    {
        $this->setSnsSetting(SnsSettingKey::HomeNotice, "<style>p{}</style><div>Closed on\n  <b>Monday</b></div><table><tr><td>Tel</td><td><a href=\"https://example.com/\">Desk</a></td></tr></table><script>x()</script>");
        $this->setSnsSetting(SnsSettingKey::HomeNoticeFormat, OperatorTextFormat::Html);

        $this->assertSame("Closed on Monday\nTel Desk (https://example.com/)", $this->read(Member::factory()->create())['notice']);
    }

    public function test_an_older_issue_reads_by_its_day_and_a_day_without_one_says_so(): void
    {
        $viewer = Member::factory()->create();
        $this->issue('2026-08-25', [[HomeIssueSection::Stories, Diary::factory()->create()]]);
        $this->issue('2026-08-27', []);
        $this->setSnsSetting(SnsSettingKey::HomeNotice, 'Closed on Monday');

        $page = $this->read($viewer, ['date' => '2026-08-25']);

        $this->assertSame(['2026-08-25', '2026-08-27', null, false], [$page['date'], $page['nextDate'], $page['notice'], $page['isCurrent']]);
        $this->assertCount(1, $page['stories']);
        $this->assertSame('2026-08-27', $this->read($viewer, ['date' => ''])['date']);
        foreach (['2026-08-26', '2026-02-30', 'yesterday'] as $date) {
            $this->assertTrue($this->ask($viewer, ['date' => $date])['isError'], $date);
        }
    }

    public function test_before_the_first_issue_it_has_the_newest_posts(): void
    {
        $diary = Diary::factory()->create(['visibility' => Visibility::Members, 'created_at' => now()]);
        cache()->put('home-issue:attempted:'.now()->toDateString(), true);

        $page = $this->read(Member::factory()->create());

        $this->assertNull($page['date']);
        $this->assertSame([$diary->id], array_column($page['stories'], 'id'));
    }

    public function test_a_block_the_administrator_took_out_is_not_told(): void
    {
        $this->issue('2026-08-27', [[HomeIssueSection::Newcomers, Member::factory()->create()]]);
        $this->setSnsSetting(SnsSettingKey::HomeBlocks, 'issue:-newcomers');

        $this->assertSame([], $this->read(Member::factory()->create())['newcomers']);
    }

    public function test_a_site_of_classic_alone_does_not_offer_it(): void
    {
        $token = $this->token(Member::factory()->create());
        $listed = fn (): array => array_column($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$token])->assertOk()->json('result.tools'), 'name');
        $this->assertContains('read-front-page', $listed());

        config(['openpne.surface_mode' => 'classic_only']);

        $this->assertNotContains('read-front-page', $listed());
    }

    /** @param  list<array{HomeIssueSection, Model}>  $items */
    private function issue(string $date, array $items): void
    {
        $day = CarbonImmutable::parse($date);
        $window = HomeIssueDay::window($day);
        $issue = HomeIssue::factory()->create(['issue_date' => $day->toDateString(), 'window_start' => $window->start, 'published_at' => $window->end]);
        foreach ($items as $rank => [$section, $source]) {
            HomeIssueItem::factory()->forSource($source)->create(['home_issue_id' => $issue->getKey(), 'section' => $section, 'rank' => $rank + 1]);
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function read(Member $member, array $arguments = []): array
    {
        $result = $this->ask($member, $arguments);
        $this->assertFalse($result['isError'], json_encode($result['content'], JSON_UNESCAPED_UNICODE));

        return $result['structuredContent'];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function ask(Member $member, array $arguments): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'read-front-page', 'arguments' => (object) $arguments],
        ], ['Authorization' => 'Bearer '.$this->token($member)])->assertOk()->json('result');
    }
}
