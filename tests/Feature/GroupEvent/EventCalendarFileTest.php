<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\EventCalendarFile;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\GroupEvent;
use App\Models\Member;
use PHPUnit\Framework\Attributes\DataProvider;

/** The .ics file of an event. The clock of the site is nine hours ahead of the UTC it is written in. */
class EventCalendarFileTest extends GroupEventTestCase
{
    private const string URL = 'https://sns.example.com/events/7';

    /** @param  array<string, mixed>  $attributes  an event that is not saved: the file is made from its values alone */
    private function made(array $attributes = []): GroupEvent
    {
        return (new GroupEvent)->forceFill([
            'id' => 7, 'created_at' => '2026-10-01 00:00:00', 'name' => '撮影会', 'open_date' => '2026-12-31', 'open_date_comment' => '', 'area' => '', ...$attributes,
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
        $lines = $this->lines($this->made(['open_time' => '08:30', 'open_date_comment' => '雨天中止', 'area' => '　代々木公園　']));

        $this->assertMatchesRegularExpression('/^UID:event-7-[0-9a-f]{16}@sns\.example\.com$/', $lines[4]);
        unset($lines[4]);
        $this->assertSame([
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//OpenPNE//OpenPNE//EN',
            'BEGIN:VEVENT',
            'DTSTAMP:20261010T030000Z',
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
        $lines = $this->lines($this->made());

        $this->assertContains('DTSTART;VALUE=DATE:20261231', $lines);
        $this->assertContains('DTEND;VALUE=DATE:20270101', $lines);
        $this->assertContains('DESCRIPTION:'.self::URL, $lines);
        $this->assertStringNotContainsString('LOCATION', implode("\n", $lines));
    }

    /** What a member wrote cannot end its line and start a property or an event of its own. */
    public function test_text_is_escaped(): void
    {
        $lines = $this->lines($this->made(['name' => "a\\b;c,d\x07", 'area' => "Hall 1\r\nURL:https://evil.example\rEND:VEVENT\nx"]));

        $this->assertContains('SUMMARY:a\\\\b\;c\,d', $lines);
        $this->assertContains('LOCATION:Hall 1\nURL:https://evil.example\nEND:VEVENT\nx', $lines);
        $this->assertCount(1, array_keys($lines, 'END:VEVENT', true));
    }

    public function test_a_long_line_is_folded_between_characters(): void
    {
        foreach (['x', 'xx', 'xxx'] as $offset) {
            $event = $this->made(['area' => $area = $offset.str_repeat('公園📷', 60)]);

            foreach (explode("\r\n", EventCalendarFile::contents($event, self::URL)) as $line) {
                $this->assertLessThanOrEqual(75, strlen($line));
                $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
            }
            $this->assertContains('LOCATION:'.$area, $this->lines($event));
        }
    }

    public function test_adding_an_event_again_is_the_same_entry_until_it_changes(): void
    {
        $uid = fn (array $attributes): string => $this->lines($this->made($attributes))[4];
        $first = $uid(['open_time' => '10:00', 'body' => 'x']);

        $this->travel(1)->day();
        $this->assertSame($first, $uid(['open_time' => '10:00', 'body' => 'Bring a camera.', 'updated_at' => now()]));
        $this->assertNotSame($first, $uid(['open_time' => '11:00']));
        $this->assertNotSame($first, $uid(['open_time' => '10:00', 'id' => 8]));
    }

    #[DataProvider('fileNames')]
    public function test_the_file_has_the_events_name(string $name, string $expected): void
    {
        $disposition = EventCalendarFile::disposition($this->made(['name' => $name]));

        $this->assertStringStartsWith('inline; filename=', $disposition);
        $sent = preg_match("/filename\*=utf-8''(.+)$/", $disposition, $m) === 1
            ? rawurldecode($m[1])
            : trim(substr($disposition, strlen('inline; filename=')), '"');
        $this->assertSame($expected, $sent);
    }

    /** @return iterable<string, array{string, string}> */
    public static function fileNames(): iterable
    {
        yield 'Japanese' => ['撮影会', '撮影会.ics'];
        yield 'a date with a slash' => ['10/3 撮影会', '10-3 撮影会.ics'];
        yield 'a path' => ['..\\../etc', 'etc.ics'];
        yield 'a percent sign' => ['50% off', '50% off.ics'];
        yield 'nothing left' => ['???', 'event-7.ics'];
        yield 'too long for a file system' => [str_repeat('祭', 80), str_repeat('祭', 66).'.ics'];
    }

    public function test_the_address_answers_with_the_file_and_sends_a_guest_by_way_of_the_login_to_the_event(): void
    {
        $event = $this->event(['name' => 'Walk']);
        $file = route('group.events.calendar', $event);

        // The login was ended while the page stood open, and the button is pressed.
        $this->get($file)->assertRedirect(route('login'))->assertSessionHas('url.intended', $file);

        $this->actingAs(Member::factory()->create());
        $this->get($file, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->assertRedirect(route('group.events.show', $event));

        $response = $this->get($file)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->assertHeader('Content-Disposition', EventCalendarFile::disposition($event));
        $this->assertStringContainsString('URL:'.route('group.events.show', $event), $response->getContent());
    }
}
