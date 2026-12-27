<?php

declare(strict_types=1);

namespace Tests\Feature\GroupCalendar;

use App\Features\GroupCalendar\CalendarEntryInput;
use App\Models\GroupCalendarEntry;
use App\Support\InputField;
use Tests\TestCase;

class CalendarEntryInputTest extends TestCase
{
    /** A field forgotten on the way in would be saved as nothing, and an edit of another field would take it away. */
    public function test_every_field_is_kept_and_read_back_as_it_was_sent(): void
    {
        $sent = [
            'title' => 'Camp', 'start' => '2027-01-05', 'end' => '2027-01-06', 'time' => '09:00', 'endTime' => '17:00',
            'place' => 'Lake', 'note' => 'Bring food', 'repeats' => 'year', 'until' => '2030-01-31', 'color' => 'teal',
        ];
        $this->assertSame(array_keys(CalendarEntryInput::fields()), array_keys($sent), 'Give the new field a value here.');

        $entry = new GroupCalendarEntry(CalendarEntryInput::check($sent)->columns());

        $this->assertSame($sent, array_map(fn (InputField $field): mixed => $field->of($entry), CalendarEntryInput::fields()));
        $this->assertSame($sent, CalendarEntryInput::over($entry, []));
    }

    public function test_the_form_stops_typing_where_the_rules_do(): void
    {
        $limits = array_filter(array_map(fn (InputField $field): ?int => $field->max, CalendarEntryInput::fields()));
        $types = (string) file_get_contents(resource_path('js/pages/group/calendar/types.ts'));

        preg_match('/^export const ENTRY_LIMITS = \{ (.+) \} as const;$/m', $types, $found);
        $this->assertSame(implode(', ', array_map(fn (string $name, int $max): string => "{$name}: {$max}", array_keys($limits), $limits)), $found[1] ?? null);
    }
}
