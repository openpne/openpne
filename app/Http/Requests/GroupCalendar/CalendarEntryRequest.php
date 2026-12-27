<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupCalendar;

use App\Features\GroupCalendar\CalendarWindow;
use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\EntryColor;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Features\GroupCalendar\Repeat;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use App\Rules\FourDigitYear;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** One entry of a group's calendar or of the member's own, new or changed. */
class CalendarEntryRequest extends FormRequest
{
    /** Before validation, whose answer would tell someone who may not write here that they reached a form. */
    public function authorize(): bool
    {
        $group = $this->route('group');
        $viewer = $this->user();
        abort_unless($viewer instanceof Member && match (true) {
            $group instanceof Group => GroupCalendarAccess::canWrite($group, $viewer),
            // Which entry is theirs, the controller finds out.
            default => $this->routeIs('group.calendar.own.*') && GroupCalendarAccess::canKeepOwn($viewer),
        }, 404);

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'start' => ['bail', 'required', 'date_format:Y-m-d', new FourDigitYear, 'after_or_equal:'.CalendarWindow::FIRST_DAY],
            'end' => ['bail', 'required', 'date_format:Y-m-d', new FourDigitYear, 'after_or_equal:start', 'before_or_equal:'.CalendarWindow::LAST_DAY],
            'time' => ['nullable', 'date_format:H:i'],
            'endTime' => ['nullable', 'date_format:H:i'],
            'place' => ['nullable', 'string', 'max:200'],
            'note' => ['nullable', 'string', 'max:2000'],
            'repeats' => ['nullable', Rule::enum(Repeat::class)],
            // The form keeps a last day it no longer shows.
            'until' => ['exclude_without:repeats', 'bail', 'nullable', 'date_format:Y-m-d', new FourDigitYear, 'after_or_equal:start', 'before_or_equal:'.CalendarWindow::LAST_DAY],
            'color' => ['nullable', Rule::enum(EntryColor::class)],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            // Not the request's own input: the MCP tools check what they were sent by these rules too.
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

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'title.required' => __('Enter what is planned.'),
            'end.after_or_equal' => __('The end has to come after the start.'),
            'until.after_or_equal' => __('The end has to come after the start.'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'title' => __('What is planned'),
            'start' => __('First day'),
            'end' => __('Last day'),
            'time' => __('Start time (optional)'),
            'endTime' => __('End time (optional)'),
            'place' => __('Place (optional)'),
            'note' => __('Note (optional)'),
            'repeats' => __('Repeats'),
            'until' => __('Repeats until (optional)'),
            'color' => __('Color'),
        ];
    }

    public function entry(): CalendarEntryData
    {
        return self::entryOf($this->validated(), keepsRepeats: ! $this->has('repeats'), keepsColor: ! $this->has('color'));
    }

    /** @param  array<string, mixed>  $sent  what the rules let through */
    public static function entryOf(array $sent, bool $keepsRepeats = false, bool $keepsColor = false): CalendarEntryData
    {
        return new CalendarEntryData(
            title: $sent['title'],
            startDate: $sent['start'],
            endDate: $sent['end'],
            startTime: $sent['time'] ?? null,
            endTime: $sent['endTime'] ?? null,
            place: $sent['place'] ?? null,
            note: $sent['note'] ?? null,
            repeats: Repeat::tryFrom($sent['repeats'] ?? ''),
            repeatsUntil: $sent['until'] ?? null,
            keepsRepeats: $keepsRepeats,
            color: EntryColor::tryFrom($sent['color'] ?? ''),
            keepsColor: $keepsColor,
        );
    }
}
