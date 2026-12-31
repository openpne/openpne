<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Features\Home\Data\HomeIssueDay;
use App\Models\HomeIssue;
use App\Models\Member;
use App\Support\ModernHome;
use App\Support\OperatorTextFormat;
use App\Support\SnsSettingKey;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class HomeNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-28 06:00:00');
        config(['openpne.surface_mode' => 'modern_only']);
    }

    public function test_the_issue_home_opens_with_the_notice_and_the_digest_beside_it_does_not(): void
    {
        $this->setSnsSetting(SnsSettingKey::HomeNotice, 'Hello **all**');
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('home/issue')
                ->where('notice.body', 'Hello **all**')
                ->where('notice.bodyHtml', fn (string $html): bool => str_contains($html, '<strong>all</strong>')));

        $this->actingAs($member)->get('/dashboard')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('dashboard')->where('notice', null));
    }

    public function test_the_digest_home_opens_with_the_notice_and_the_issue_beside_it_does_not(): void
    {
        $this->setSnsSetting(SnsSettingKey::ModernHome, ModernHome::WhatsNew);
        $this->setSnsSetting(SnsSettingKey::HomeNotice, 'Hello');
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('dashboard')->where('notice.body', 'Hello'));

        $this->actingAs($member)->get('/home/latest')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('home/issue')->where('notice', null));
    }

    public function test_a_past_day_carries_no_notice(): void
    {
        $this->setSnsSetting(SnsSettingKey::HomeNotice, 'Hello');
        $day = CarbonImmutable::parse('2026-08-26');
        $window = HomeIssueDay::window($day);
        HomeIssue::factory()->create(['issue_date' => $day->toDateString(), 'window_start' => $window->start, 'published_at' => $window->end]);

        $this->actingAs(Member::factory()->create())->get('/home/2026/08/26')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('home/archive')->where('notice', null));
    }

    public function test_a_blank_notice_or_one_that_renders_to_nothing_is_no_notice(): void
    {
        $member = Member::factory()->create();

        foreach (['', "  \n ", '[rules]: /rules'] as $body) {
            $this->setSnsSetting(SnsSettingKey::HomeNotice, $body);
            $this->freshRequestState();

            $this->actingAs($member)->get('/')->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('notice', null));
        }
    }

    /** Allowing HTML changes no notice written before: none becomes HTML until an administrator says that it is. */
    public function test_a_markdown_notice_is_sanitized_whatever_the_raw_html_switch_says(): void
    {
        config(['openpne.security.operator_raw_html' => true]);
        $this->setSnsSetting(SnsSettingKey::HomeNotice, "<script>alert(1)</script><style>p{}</style><form action=\"/x\"><input name=\"a\"></form>\n\n![logo](/images/logo.png) [rules](/rules) [mail](mailto:admin@example.com)");

        $this->actingAs(Member::factory()->create())->get('/')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('notice.bodyHtml', function (string $html): bool {
                foreach (['<script', '<style', '<form', '<input'] as $tag) {
                    $this->assertStringNotContainsString($tag, $html);
                }
                $this->assertStringContainsString('src="/images/logo.png"', $html);
                $this->assertStringContainsString('href="/rules"', $html);
                $this->assertStringContainsString('href="mailto:admin', $html);

                return true;
            }));
    }

    public function test_an_html_notice_is_printed_as_written_while_the_host_allows_html(): void
    {
        $html = "<div style=\"color:red\" onclick=\"x()\">\n\n    <a href=\"/rules\" target=\"_top\">rules</a> **not bold**</div>";
        config(['openpne.security.operator_raw_html' => true]);
        $this->setSnsSetting(SnsSettingKey::HomeNotice, $html);
        $this->setSnsSetting(SnsSettingKey::HomeNoticeFormat, OperatorTextFormat::Html);

        $this->actingAs(Member::factory()->create())->get('/')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('notice.bodyHtml', $html));
    }

    public function test_html_of_nothing_but_a_comment_or_a_script_is_no_notice(): void
    {
        config(['openpne.security.operator_raw_html' => true]);
        $this->setSnsSetting(SnsSettingKey::HomeNotice, "<!-- <p>next month</p> -->\n<script>x()</script>");
        $this->setSnsSetting(SnsSettingKey::HomeNoticeFormat, OperatorTextFormat::Html);

        $this->actingAs(Member::factory()->create())->get('/')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('notice', null));
    }

    public function test_an_html_notice_keeps_its_shape_and_loses_what_acts_once_the_host_allows_html_no_more(): void
    {
        $this->setSnsSetting(SnsSettingKey::HomeNotice, '<script>x()</script><p onclick="x()">See the <a href="/rules" onclick="x()">rules</a><img src="/a.png" onerror="x()"></p><style>p{}</style><form action="/x"><button onclick="x()">Go</button><input name="a"></form><iframe src="/x">x()</iframe><svg><script>x()</script></svg><a href="javascript:x()">bad</a><table><tr><td colspan="2" style="color:red"><h2>Spring</h2><ul><li>one</li></ul></td></tr></table>');
        $this->setSnsSetting(SnsSettingKey::HomeNoticeFormat, OperatorTextFormat::Html);

        $this->actingAs(Member::factory()->create())->get('/')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('notice.bodyHtml', function (string $html): bool {
                $this->assertStringContainsString('See the <a href="/rules">rules</a>', $html);
                $this->assertStringContainsString('<img src="/a.png"', $html);
                $this->assertStringNotContainsString('x()', $html);
                $this->assertStringNotContainsString('&lt;', $html);
                $this->assertDoesNotMatchRegularExpression('/<(form|button|input|iframe|svg|style|script)|style=/', $html);
                $this->assertStringContainsString('Go', $html);
                $this->assertStringContainsString('<td colspan="2"><h2>Spring</h2><ul><li>one</li></ul></td>', $html);

                return true;
            }));
    }
}
