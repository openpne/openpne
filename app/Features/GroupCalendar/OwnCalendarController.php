<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar;

use App\Features\GroupCalendar\Actions\ChangeCalendarDay;
use App\Features\GroupCalendar\Actions\CreateCalendarEntry;
use App\Features\GroupCalendar\Actions\DeleteCalendarEntry;
use App\Features\GroupCalendar\Actions\SkipCalendarDay;
use App\Features\GroupCalendar\Actions\UpdateCalendarEntry;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupCalendar\CalendarEntryRequest;
use App\Models\GroupCalendarEntry;
use App\Support\SameOriginReferer;
use App\Support\SentOnce;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** The entries that are the member's own and no group's. They are read on the calendar of every group. */
class OwnCalendarController extends Controller
{
    public function store(CalendarEntryRequest $request, CreateCalendarEntry $create, SentOnce $once): RedirectResponse
    {
        $entry = $once->write($request, GroupCalendarEntry::class, fn (): GroupCalendarEntry => $create($this->viewer(), null, $request->entry()));
        $request->session()->flash(GroupCalendarController::ADDED, $entry->getKey());

        return $this->toWhereItWasSentFrom($request);
    }

    public function update(CalendarEntryRequest $request, int $entry, UpdateCalendarEntry $update): RedirectResponse
    {
        if (($found = $this->own($entry)) === null || $update($this->viewer(), $found, $request->entry()) === null) {
            $this->gone();
        }

        return $this->toWhereItWasSentFrom($request);
    }

    /** One already gone is what was asked for: a second press is no error. */
    public function delete(Request $request, int $entry, DeleteCalendarEntry $delete): RedirectResponse
    {
        if (($found = $this->own($entry)) !== null) {
            $delete($this->viewer(), $found);
        }

        return $this->toWhereItWasSentFrom($request);
    }

    public function skip(Request $request, int $entry, SkipCalendarDay $skip): RedirectResponse
    {
        $day = $this->day($request);
        if (($found = $this->own($entry)) !== null) {
            $skip($this->viewer(), $found, $day);
        }

        return $this->toWhereItWasSentFrom($request);
    }

    public function changeDay(CalendarEntryRequest $request, int $entry, ChangeCalendarDay $change): RedirectResponse
    {
        $day = $this->day($request);
        if (($found = $this->own($entry)) === null || $change($this->viewer(), $found, $day, $request->entry()) === null) {
            $this->gone();
        }

        return $this->toWhereItWasSentFrom($request);
    }

    /** Another member's answers as one that is not there. */
    private function own(int $id): ?GroupCalendarEntry
    {
        return GroupCalendarEntry::query()->where('owner_id', $this->viewer()->getKey())->find($id);
    }

    private function gone(): never
    {
        throw ValidationException::withMessages(['title' => __('This entry has been deleted.')]);
    }

    private function day(Request $request): Carbon
    {
        return Carbon::parse($request->validate(['day' => ['required', 'date_format:Y-m-d']])['day']);
    }

    private function toWhereItWasSentFrom(Request $request): RedirectResponse
    {
        return redirect(SameOriginReferer::or($request, route('group.calendar.mine')), 303);
    }
}
