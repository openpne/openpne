<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Features\GroupCalendar\CalendarEntryInput;
use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Models\GroupCalendarEntry;
use App\Support\InputField;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/** What {@see CalendarEntryInput} takes, by the names list-calendar-entries gives it. */
trait TakesCalendarEntry
{
    /** The form's field => the tool's argument, where they are not the same. */
    private const NAMES = ['start' => 'date', 'end' => 'end_date', 'time' => 'start_time', 'endTime' => 'end_time', 'until' => 'repeats_until'];

    /**
     * Only what was sent, by the form's field names; a blank is null, as the form reads one.
     *
     * @param  list<string>  $others  the tool's further arguments
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private static function sentFields(Request $request, array $others): array
    {
        $arguments = [];
        foreach (array_keys(CalendarEntryInput::fields()) as $field) {
            $arguments[$field] = self::NAMES[$field] ?? $field;
        }
        // The answers say endDate where the arguments say end_date: dropped in silence, that would be another entry.
        $unknown = array_diff(array_keys($request->all()), $arguments, $others);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['arguments' => ['No such argument: '.implode(', ', $unknown).'. There are '.implode(', ', [...$others, ...array_values($arguments)]).'.']]);
        }

        $sent = array_intersect($arguments, array_keys($request->all()));

        return array_map(fn (string $argument): mixed => ($value = self::text($request, $argument)) === '' ? null : $value, $sent);
    }

    /**
     * @param  array<string, mixed>  $sent
     *
     * @throws ValidationException
     */
    private static function newEntry(array $sent): CalendarEntryData
    {
        return self::checked([...$sent, 'end' => $sent['end'] ?? $sent['start'] ?? null]);
    }

    /**
     * @param  array<string, mixed>  $sent
     *
     * @throws ValidationException
     */
    private static function changedEntry(GroupCalendarEntry $entry, array $sent): CalendarEntryData
    {
        return self::checked(CalendarEntryInput::over($entry, $sent));
    }

    /**
     * @param  array<string, mixed>  $fields
     *
     * @throws ValidationException
     */
    private static function checked(array $fields): CalendarEntryData
    {
        $entry = CalendarEntryInput::check($fields);
        // The form drops a last day it does not show; here somebody meant it.
        if (($fields['until'] ?? null) !== null && $entry->repeats === null) {
            throw ValidationException::withMessages(['repeats_until' => ['Only an entry that repeats has a last day of repeating: send repeats as well.']]);
        }

        return $entry;
    }

    /** @return array<string, Type> */
    private static function entryArguments(JsonSchema $schema, bool $creating): array
    {
        $arguments = [];
        foreach (CalendarEntryInput::fields() as $name => $field) {
            $needed = in_array($name, ['title', 'start'], true);
            // Null is an answer only where there is something to take away.
            $clearable = ! $creating && ! $needed;
            $type = $schema->string()->description(self::describe($name, $field, $creating));
            if ($field->choices !== null) {
                // An enum without null in it refuses null, whatever the type allows.
                $type->enum([...array_column($field->choices::cases(), 'value'), ...($clearable ? [null] : [])]);
            }
            $arguments[self::NAMES[$name] ?? $name] = match (true) {
                $creating && $needed => $type->required(),
                $clearable => $type->nullable(),
                default => $type,
            };
        }

        return $arguments;
    }

    private static function describe(string $name, InputField $field, bool $creating): string
    {
        [$what, $new, $changed] = match ($name) {
            'title' => ['What is planned; at most '.$field->max.' characters.', '', ''],
            'start' => ['The day, or the first of several, as YYYY-MM-DD on the site\'s clock.', ' Of an entry that repeats, its first time.', ' Of an entry that repeats, its first time, which moves all of them. An entry of several days keeps their number unless end_date is sent.'],
            'end' => ['The last day of an entry of several days, as YYYY-MM-DD.', ' Omitted, it is the one day.', ' Null makes it the one day.'],
            'time' => ['When it starts, as HH:MM on the site\'s clock', '; omitted, it is the whole day.', '. Null makes it the whole day.'],
            'endTime' => ['When it ends, as HH:MM, on its last day; past midnight, with the next day as end_date.', '', ' Null takes it away.'],
            'place' => ['Where; at most '.$field->max.' characters.', '', ' Null takes it away.'],
            'note' => ['What else to know; at most '.$field->max.' characters.', '', ' Null takes it away.'],
            'repeats' => ['How it comes back, reckoned from its date; month_day: the same day of each month, or its last; month_weekday: such as the third Wednesday, or the last one where its date is the 29th or later.', ' Omitted, it is once.', ' Null makes it once.'],
            'until' => ['The last day it may come back on, as YYYY-MM-DD.', ' Omitted, it has no end.', ' Null takes the end away.'],
            'color' => ['Leave it out unless the member or the group uses colors.', ' Omitted, it is that of its group.', ' Null gives it that of its group.'],
        };

        return $what.($creating ? $new : $changed);
    }
}
