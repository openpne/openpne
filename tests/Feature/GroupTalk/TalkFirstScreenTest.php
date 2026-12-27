<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupMessageMention;
use App\Models\Member;
use App\Support\FirstScreen;
use App\Support\SnsSettingKey;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;

/** That it stands where React's page then stands is for tests/e2e/first-screen.spec.ts. */
class TalkFirstScreenTest extends TalkTestCase
{
    private Group $group;

    private Member $reader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Carbon::setTestNow('2026-08-13 12:00:00');
        $this->group = $this->group();
        $this->reader = $this->memberOf($this->group);
    }

    /** @param  array<string, mixed>  $with */
    private function said(string $body, int $minute, array $with = []): GroupMessage
    {
        $at = Carbon::parse('2026-08-13 09:00:00')->addMinutes($minute);

        return GroupMessage::factory()->create(['group_id' => $this->group->getKey(), 'body' => $body, 'created_at' => $at, 'updated_at' => $at, ...$with]);
    }

    /** What the document shows before the scripts, or null when it is left to them. */
    private function firstScreen(string $query = ''): ?string
    {
        $html = $this->actingAs($this->reader)->get("/groups/{$this->group->getKey()}/talk{$query}")->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<div id="app">(.*)<div id="did-not-load"~s', $html, $found));

        return str_contains($found[1], 'data-first-screen') ? $found[1] : null;
    }

    public function test_the_document_shows_the_talk_and_the_scripts_wait_for_it(): void
    {
        $this->said('Good morning', 0);

        $this->assertStringContainsString('Good morning', (string) $this->firstScreen());
        $html = (string) $this->get("/groups/{$this->group->getKey()}/talk")->getContent();
        $this->assertStringContainsString('<template id="scripts">', $html);
        $this->assertStringContainsString('<script data-page="app" type="application/json">', $html);
    }

    public function test_what_a_member_wrote_is_text(): void
    {
        $name = '<b>Eve</b>';
        $eve = Member::factory()->create(['name' => $name]);
        $message = $this->said('@<b>Eve</b> <script>alert(1)</script> " onload=x https://example.com/?a=1&b="><img src=x>', 0, ['member_id' => $eve->getKey()]);
        GroupMessageMention::create(['group_message_id' => $message->getKey(), 'member_id' => $eve->getKey(), 'offset' => 0, 'length' => mb_strlen("@{$name}")]);
        $this->group->update(['name' => '<i>Room</i>']);

        $screen = (string) $this->firstScreen();
        foreach (['<b>', '<i>', '<script>alert', '<img src=x', 'onload=x "'] as $raw) {
            $this->assertStringNotContainsString($raw, $screen);
        }
        $this->assertStringContainsString("/member/{$eve->getKey()}\" class=\"text-link underline\">@&lt;b&gt;Eve&lt;/b&gt;</a>", $screen);
        $this->assertStringContainsString('&lt;i&gt;Room&lt;/i&gt;', $screen);
    }

    public function test_an_address_with_a_place_in_it_is_left_to_the_scripts(): void
    {
        $message = $this->said('Good morning', 0);

        $this->assertNull($this->firstScreen("?m={$message->getKey()}"));
    }

    public function test_a_talk_without_messages_is_left_to_the_scripts(): void
    {
        $this->assertNull($this->firstScreen());
    }

    public function test_someone_who_may_only_read_is_left_to_the_scripts(): void
    {
        $this->said('Good morning', 0);
        $this->reader = Member::factory()->create();

        $this->assertNull($this->firstScreen());
    }

    public function test_a_notice_above_the_page_leaves_it_to_the_scripts(): void
    {
        $this->said('Good morning', 0);
        $this->withSession(['status' => 'Saved.']);

        $this->assertNull($this->firstScreen());
    }

    public function test_a_site_open_for_reading_alone_is_left_to_the_scripts(): void
    {
        $this->said('Good morning', 0);
        $page = $this->actingAs($this->reader)->get("/groups/{$this->group->getKey()}/talk")->inertiaPage();
        $this->assertNotNull(FirstScreen::of($page));

        // Not by the file that declares it, which every test running at the time would see.
        $page['props']['readOnly'] = true;
        $this->assertNull(FirstScreen::of($page));
    }

    public function test_a_script_of_the_sites_own_finds_the_page_itself(): void
    {
        $this->said('Good morning', 0);
        config(['openpne.security.operator_raw_html' => true]);
        $this->setSnsSetting(SnsSettingKey::ModernHtmlHead, '<meta name="a" content="b">');
        $this->assertNotNull($this->firstScreen());

        $this->setSnsSetting(SnsSettingKey::ModernHtmlBodyEnd, '<script>document.querySelector("header")</script>');
        $this->assertNull($this->firstScreen());
    }

    /** @return array<string, array{string, bool}> */
    public static function days(): array
    {
        return [
            'a day and a time' => ['8月20日 18:30に集合です', true],
            'a weekday' => ['土曜日の3時にどうですか', true],
            'a day called off' => ['8月20日 18:30の集合は中止です', false],
            'a price' => ['1個 300円でした', false],
            'an address' => ['https://example.com/2026/08/20/18:30', false],
        ];
    }

    /** React may put a button under it that offers the calendar, and what is above it would stand too low. */
    #[DataProvider('days')]
    public function test_a_message_that_may_name_a_day_is_left_out_with_what_is_above_it(string $body, bool $leftOut): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupCalendarEnabled, true);
        for ($minute = 0; $minute < 60; $minute++) {
            $this->said("line {$minute}.", $minute);
        }
        $this->said($body, 60);
        $this->said('the last', 61);

        $screen = (string) $this->firstScreen();
        $this->assertStringContainsString('the last', $screen);
        $this->assertSame(! $leftOut, str_contains($screen, 'line 59.'));
    }

    public function test_a_weekday_that_has_gone_by_is_drawn(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupCalendarEnabled, true);
        $this->said('Good morning', 0);
        $this->said('土曜日の3時にどうですか', 1);
        $this->said('the last', 2);

        // Said on a Thursday.
        Carbon::setTestNow('2026-08-14 12:00:00');
        $this->assertNull($this->firstScreen());
        Carbon::setTestNow('2026-08-15 12:00:00');
        $this->assertNotNull($this->firstScreen());
    }

    public function test_a_31st_is_looked_for_past_the_months_without_one(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupCalendarEnabled, true);
        $this->said('Good morning', 0);
        $message = $this->said('31日 19時に集合', 1);
        $this->said('the last', 2);

        Carbon::setTestNow('2026-09-20 12:00:00');
        $this->assertNull($this->firstScreen());
        $message->update(['body' => '12日 19時に集合']);
        $this->assertNotNull($this->firstScreen());
    }

    public function test_a_short_talk_with_a_message_it_cannot_draw_is_left_to_the_scripts(): void
    {
        $this->said('Good morning', 0);
        $this->said('8月20日 18:30に集合です', 1);
        $this->said('the last', 2);

        $this->assertNull($this->firstScreen());
    }
}
