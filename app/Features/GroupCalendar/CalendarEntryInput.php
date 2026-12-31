<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar;

use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Models\GroupCalendarEntry;
use App\Rules\FourDigitYear;
use App\Support\IdentityColor;
use App\Support\InputField;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** What an entry of a calendar takes. The form and the AI tools both read it here. */
final class CalendarEntryInput
{
    /** @return array<string, InputField> by the name the form sends */
    public static function fields(): array
    {
        $day = ['date_format:Y-m-d', new FourDigitYear];
        $notPast = 'before_or_equal:'.CalendarWindow::LAST_DAY;

        return [
            'title' => new InputField('title', __('What is planned'), ['required'], max: 200),
            'start' => new InputField('start_date', __('First day'), ['bail', 'required', ...$day, 'after_or_equal:'.CalendarWindow::FIRST_DAY]),
            'end' => new InputField('end_date', __('Last day'), ['bail', 'required', ...$day, 'after_or_equal:start', $notPast]),
            'time' => new InputField('start_time', __('Start time (optional)'), ['nullable', 'date_format:H:i']),
            'endTime' => new InputField('end_time', __('End time (optional)'), ['nullable', 'date_format:H:i']),
            'place' => new InputField('place', __('Place (optional)'), ['nullable'], max: 200),
            'note' => new InputField('note', __('Note (optional)'), ['nullable'], max: 2000),
            'repeats' => new InputField('repeats', __('Repeats'), ['nullable'], choices: Repeat::class),
            // The form keeps a last day it no longer shows.
            'until' => new InputField('repeats_until', __('Repeats until (optional)'), ['exclude_without:repeats', 'bail', 'nullable', ...$day, 'after_or_equal:start', $notPast]),
            'color' => new InputField('color', __('Color'), ['nullable'], choices: IdentityColor::class),
        ];
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return array_map(fn (InputField $field): array => $field->rules(), self::fields());
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return array_map(fn (InputField $field): string => $field->label, self::fields());
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'title.required' => __('Enter what is planned.'),
            'end.after_or_equal' => __('The end has to come after the start.'),
            'until.after_or_equal' => __('The end has to come after the start.'),
        ];
    }

    /** What no field shows alone. */
    public static function together(ValidatorContract $validator): void
    {
        $validator->after(function (ValidatorContract $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $sent = $validator->getData();
            $time = $sent['time'] ?? '';
            $endTime = $sent['endTime'] ?? '';
            $start = Carbon::parse($sent['start']);
            $end = Carbon::parse($sent['end']);
            // Rounded: a day on which the clock is put forward at midnight begins at 01:00.
            $daysMore = (int) round($start->diffInDays($end));
            if ($daysMore >= GroupCalendarEntry::MAX_DAYS) {
                $validator->errors()->add('end', __('An entry can run for a year at most.'));
            }
            $repeats = Repeat::tryFrom((string) ($sent['repeats'] ?? ''));
            if ($repeats !== null && $daysMore >= $repeats->longest()) {
                $validator->errors()->add('repeats', __('It lasts longer than the time until it comes again.'));
            }
            if ($endTime !== '' && $time === '') {
                $validator->errors()->add('endTime', __('Enter a start time as well.'));
            } elseif ($endTime !== '' && $start->equalTo($end) && $endTime <= $time) {
                $validator->errors()->add('endTime', __('The end has to come after the start.'));
            }
        });
    }

    /**
     * For a door that has no form request of its own.
     *
     * @param  array<string, mixed>  $sent
     *
     * @throws ValidationException
     */
    public static function check(array $sent): CalendarEntryData
    {
        $validator = Validator::make($sent, self::rules(), self::messages(), self::labels());
        self::together($validator);

        return self::data($validator->validate());
    }

    /**
     * The whole entry where only a part of it was sent. What hangs on something that was taken away or moved goes with it.
     *
     * @param  array<string, mixed>  $sent
     * @return array<string, mixed>
     */
    public static function over(GroupCalendarEntry $entry, array $sent): array
    {
        $whole = [...array_map(fn (InputField $field): mixed => $field->of($entry), self::fields()), ...$sent];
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

        return $whole;
    }

    /** @param  array<string, mixed>  $valid  what the rules let through */
    public static function data(array $valid, bool $keepsRepeats = false, bool $keepsColor = false): CalendarEntryData
    {
        return new CalendarEntryData(
            title: $valid['title'],
            startDate: $valid['start'],
            endDate: $valid['end'],
            startTime: $valid['time'] ?? null,
            endTime: $valid['endTime'] ?? null,
            place: $valid['place'] ?? null,
            note: $valid['note'] ?? null,
            repeats: Repeat::tryFrom($valid['repeats'] ?? ''),
            repeatsUntil: $valid['until'] ?? null,
            keepsRepeats: $keepsRepeats,
            color: IdentityColor::tryFrom($valid['color'] ?? ''),
            keepsColor: $keepsColor,
        );
    }
}
