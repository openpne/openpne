<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\EntryColor;
use App\Features\GroupCalendar\Repeat;
use App\Http\Requests\GroupCalendar\CalendarEntryRequest;
use App\Models\GroupCalendarEntry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/** What stands in the calendar and when, by the names list-calendar-entries gives them, under the form's own rules. */
trait TakesCalendarEntry
{
    /** The tool's argument => the form's field. */
    private const FIELDS = [
        'title' => 'title', 'date' => 'start', 'end_date' => 'end', 'start_time' => 'time', 'end_time' => 'endTime',
        'place' => 'place', 'note' => 'note', 'repeats' => 'repeats', 'repeats_until' => 'until', 'color' => 'color',
    ];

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
        // The answers say endDate where the arguments say end_date: dropped in silence, that would be another entry.
        $unknown = array_diff(array_keys($request->all()), array_keys(self::FIELDS), $others);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['arguments' => ['No such argument: '.implode(', ', $unknown).'. There are '.implode(', ', [...$others, ...array_keys(self::FIELDS)]).'.']]);
        }

        $fields = [];
        foreach (array_keys($request->only(array_keys(self::FIELDS))) as $argument) {
            $value = self::text($request, $argument);
            $fields[self::FIELDS[$argument]] = $value === '' ? null : $value;
        }

        return $fields;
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
     * What was sent, put over the entry as it stands. What hangs on something that was taken away or moved goes with it.
     *
     * @param  array<string, mixed>  $sent
     *
     * @throws ValidationException
     */
    private static function changedEntry(GroupCalendarEntry $entry, array $sent): CalendarEntryData
    {
        $whole = [
            'title' => $entry->title,
            'start' => $entry->start_date->format('Y-m-d'),
            'end' => $entry->end_date->format('Y-m-d'),
            'time' => $entry->start_time,
            'endTime' => $entry->end_time,
            'place' => $entry->place,
            'note' => $entry->note,
            'repeats' => $entry->repeats?->value,
            'until' => $entry->repeats_until?->format('Y-m-d'),
            'color' => $entry->color?->value,
            ...$sent,
        ];
        if (array_key_exists('end', $sent)) {
            $whole['end'] = $sent['end'] ?? $whole['start'];
        } elseif (isset($sent['start'])) {
            // One of three days stays one of three days; a day that is none is left for the rules to refuse.
            $whole['end'] = is_string($sent['start']) && Validator::make($sent, ['start' => ['date_format:Y-m-d']])->passes()
                ? Carbon::parse($sent['start'])->addDays($entry->daysMore())->format('Y-m-d')
                : $sent['start'];
        }
        if ($whole['time'] === null && ! isset($sent['endTime'])) {
            $whole['endTime'] = null;
        }
        if ($whole['repeats'] === null && ! isset($sent['until'])) {
            $whole['until'] = null;
        }

        return self::checked($whole);
    }

    /**
     * @param  array<string, mixed>  $fields
     *
     * @throws ValidationException
     */
    private static function checked(array $fields): CalendarEntryData
    {
        $form = new CalendarEntryRequest;
        $validator = Validator::make($fields, $form->rules(), $form->messages(), $form->attributes());
        $form->withValidator($validator);
        $valid = $validator->validate();

        // The form drops a last day it does not show; here somebody meant it.
        if (($fields['until'] ?? null) !== null && ($valid['repeats'] ?? null) === null) {
            throw ValidationException::withMessages(['repeats_until' => ['Only an entry that repeats has a last day of repeating: send repeats as well.']]);
        }

        return CalendarEntryRequest::entryOf($valid);
    }

    /** @return array<string, Type> */
    private static function entryArguments(JsonSchema $schema, bool $creating): array
    {
        $needed = fn (Type $type): Type => $creating ? $type->required() : $type;
        $clears = $creating ? '' : ' Null takes it away.';
        // Null is an answer only where there is something to take away.
        $clearable = fn (Type $type): Type => $creating ? $type : $type->nullable();

        return [
            'title' => $needed($schema->string())->description('What is planned, in a few words; at most 200 characters.'),
            'date' => $needed($schema->string())->description('The day, or the first of several, as YYYY-MM-DD on the site\'s clock.'
                .($creating ? ' Of an entry that repeats, its first time.' : ' Of an entry that repeats, its first time, which moves all of them. An entry of several days keeps their number unless end_date is sent.')),
            'end_date' => $clearable($schema->string())->description('The last day of an entry of several days, as YYYY-MM-DD.'.($creating ? ' Omitted, it is the one day.' : ' Null makes it the one day.')),
            'start_time' => $clearable($schema->string())->description('When it starts, as HH:MM on the site\'s clock'.($creating ? '; omitted, it is the whole day.' : '. Null makes it the whole day.')),
            'end_time' => $clearable($schema->string())->description('When it ends, as HH:MM, on its last day; one past midnight needs the next day as end_date.'.$clears),
            'place' => $clearable($schema->string())->description('Where; at most 200 characters.'.$clears),
            'note' => $clearable($schema->string())->description('What else to know; at most 2000 characters.'.$clears),
            // An enum without null in it refuses null, whatever the type allows.
            'repeats' => $clearable($schema->string()->enum([...array_column(Repeat::cases(), 'value'), ...($creating ? [] : [null])]))
                ->description('How it comes back, reckoned from its date: week, two_weeks, month_day (the same day of each month, or its last), month_weekday (such as the third Wednesday; from the 29th on, the last), year.'.($creating ? ' Omitted, it is once.' : ' Null makes it once.')),
            'repeats_until' => $clearable($schema->string())->description('The last day it may come back on, as YYYY-MM-DD.'.($creating ? ' Omitted, it has no end.' : ' Null takes the end away.')),
            'color' => $clearable($schema->string()->enum([...array_column(EntryColor::cases(), 'value'), ...($creating ? [] : [null])]))
                ->description('The color it is drawn in, to tell kinds of entries apart; leave it out unless the member or the group uses colors.'.($creating ? ' Omitted, it is that of its group.' : ' Null gives it that of its group.')),
        ];
    }
}
