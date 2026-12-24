<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\EventCalendarFile;
use App\Features\GroupTopic\TopicReadAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EventCalendarFileTest extends TestCase
{
    use RefreshDatabase;

    private const string URL = 'https://sns.example.com/events/7';

    protected function setUp(): void
    {
        parent::setUp();
        date_default_timezone_set('Asia/Tokyo');
        config(['app.timezone' => 'Asia/Tokyo']);
        Carbon::setTestNow('2026-12-24 12:00:00');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        date_default_timezone_set('UTC');
    }

    /** @param  array<string, mixed>  $attributes */
    private function event(array $attributes = []): GroupEvent
    {
        return GroupEvent::factory()->create([
            'name' => '撮影会', 'open_date' => '2026-12-31', 'open_date_comment' => '', 'area' => '', ...$attributes,
        ]);
    }

    /** @return list<string> the file's lines, joined again where they were folded */
    private function lines(GroupEvent $event): array
    {
        $contents = EventCalendarFile::contents($event, self::URL);
        $this->assertStringEndsWith("\r\n", $contents);

        return explode("\r\n", rtrim(str_replace("\r\n ", '', $contents)));
    }

    public function test_the_whole_file(): void
    {
        $lines = $this->lines($this->event(['open_time' => '08:30', 'open_date_comment' => '雨天中止', 'area' => '代々木公園']));

        $this->assertMatchesRegularExpression('/^UID:event-\d+-[0-9a-f]{16}@sns\.example\.com$/', $lines[4]);
        unset($lines[4]);
        $this->assertSame([
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//OpenPNE//OpenPNE//EN',
            'BEGIN:VEVENT',
            'DTSTAMP:20261224T030000Z',
            // 08:30 in Tokyo is the day before in UTC.
            'DTSTART:20261230T233000Z',
            'DTEND:20261231T003000Z',
            'SUMMARY:撮影会',
            'LOCATION:代々木公園',
            'DESCRIPTION:雨天中止\n'.self::URL,
            'URL:'.self::URL,
            'END:VEVENT',
            'END:VCALENDAR',
        ], array_values($lines));
    }

    public function test_an_event_without_a_start_time_takes_its_whole_day(): void
    {
        $lines = $this->lines($this->event());

        $this->assertContains('DTSTART;VALUE=DATE:20261231', $lines);
        $this->assertContains('DTEND;VALUE=DATE:20270101', $lines);
        $this->assertContains('DESCRIPTION:'.self::URL, $lines);
        $this->assertStringNotContainsString('LOCATION', implode("\n", $lines));
    }

    /** What a member wrote cannot end its line and start a property or an event of its own. */
    public function test_text_is_escaped(): void
    {
        $lines = $this->lines($this->event([
            'name' => "a\\b;c,d\x07",
            'area' => "Hall 1\r\nURL:https://evil.example\rEND:VEVENT\nx",
        ]));

        $this->assertContains('SUMMARY:a\\\\b\;c\,d', $lines);
        $this->assertContains('LOCATION:Hall 1\nURL:https://evil.example\nEND:VEVENT\nx', $lines);
        $this->assertCount(1, array_keys($lines, 'END:VEVENT', true));
    }

    public function test_a_long_line_is_folded_between_characters(): void
    {
        foreach (['x', 'xx', 'xxx'] as $offset) {
            $area = $offset.str_repeat('公園📷', 60);
            $event = $this->event(['area' => $area]);

            foreach (explode("\r\n", EventCalendarFile::contents($event, self::URL)) as $line) {
                $this->assertLessThanOrEqual(75, strlen($line));
                $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
            }
            $this->assertContains('LOCATION:'.$area, $this->lines($event));
        }
    }

    public function test_adding_an_event_again_is_the_same_entry_until_it_changes(): void
    {
        $event = $this->event(['open_time' => '10:00']);
        $uid = $this->lines($event)[4];

        Carbon::setTestNow('2026-12-25 12:00:00');
        $event->update(['body' => 'Bring a camera.']);
        $this->assertSame($uid, $this->lines($event)[4]);

        $event->update(['open_time' => '11:00']);
        $this->assertNotSame($uid, $this->lines($event)[4]);
        $this->assertNotSame($uid, $this->lines($this->event(['open_time' => '10:00']))[4]);
    }

    #[DataProvider('fileNames')]
    public function test_the_file_has_the_events_name(string $name, string $expected): void
    {
        $event = $this->event(['name' => $name]);
        $expected = str_replace('{id}', (string) $event->getKey(), $expected);

        $response = $this->actingAs(Member::factory()->create())->get(route('group.events.calendar', $event))
            ->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8');

        $disposition = $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('inline; filename=', $disposition);
        $sent = preg_match("/filename\*=utf-8''(.+)$/", $disposition, $m) === 1
            ? rawurldecode($m[1])
            : trim(substr($disposition, strlen('inline; filename=')), '"');
        $this->assertSame($expected, $sent);
        $this->assertStringContainsString('URL:'.route('group.events.show', $event), $response->getContent());
    }

    /** @return iterable<string, array{string, string}> */
    public static function fileNames(): iterable
    {
        yield 'Japanese' => ['撮影会', '撮影会.ics'];
        yield 'a date with a slash' => ['10/3 撮影会', '10-3 撮影会.ics'];
        yield 'a path' => ['..\\../etc', 'etc.ics'];
        yield 'a percent sign' => ['50% off', '50% off.ics'];
        yield 'nothing left' => ['???', 'event-{id}.ics'];
        yield 'too long for a file system' => [str_repeat('祭', 80), str_repeat('祭', 66).'.ics'];
    }

    /** The login was ended while the page stood open, and the button is pressed. */
    public function test_a_guest_who_signs_in_on_the_way_to_the_file_lands_on_the_event(): void
    {
        $event = $this->event();
        $this->get(route('group.events.calendar', $event))
            ->assertRedirect(route('login'))->assertSessionHas('url.intended', route('group.events.calendar', $event));

        $this->actingAs(Member::factory()->create())
            ->get(route('group.events.calendar', $event), ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->assertRedirect(route('group.events.show', $event));
    }

    public function test_only_who_may_read_the_event_gets_the_file(): void
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $event = $this->event(['group_id' => $group->getKey()]);

        $this->get(route('group.events.calendar', $event))->assertRedirect(route('login'));
        $this->actingAs(Member::factory()->create())->get(route('group.events.calendar', $event))->assertNotFound();
    }
}
