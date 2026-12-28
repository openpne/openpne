<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupCalendar;

use App\Features\GroupCalendar\CalendarEntryInput;
use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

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
        return CalendarEntryInput::rules();
    }

    public function withValidator(Validator $validator): void
    {
        CalendarEntryInput::together($validator);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return CalendarEntryInput::messages();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return CalendarEntryInput::labels();
    }

    public function entry(): CalendarEntryData
    {
        return CalendarEntryInput::data($this->validated(), keepsRepeats: ! $this->has('repeats'), keepsColor: ! $this->has('color'));
    }
}
