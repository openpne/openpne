<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar;

use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupCalendar\Actions\AddMessageToCalendar;
use App\Features\GroupCalendar\Actions\ChangeCalendarDay;
use App\Features\GroupCalendar\Actions\CreateCalendarEntry;
use App\Features\GroupCalendar\Actions\DeleteCalendarEntry;
use App\Features\GroupCalendar\Actions\SkipCalendarDay;
use App\Features\GroupCalendar\Actions\UpdateCalendarEntry;
use App\Features\GroupCalendar\Queries\CalendarItems;
use App\Features\GroupCalendar\Serializers\CalendarSerializer;
use App\Features\GroupEvent\OwnEventParts;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Features\GroupTalk\Queries\ReplyReferences;
use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupCalendar\CalendarEntryRequest;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SameOriginReferer;
use App\Support\SentOnce;
use App\Support\SurfaceResolver;
use App\Support\ViewerRelations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The calendar of a group, and of every group a member is in. Modern only, as OpenPNE 3 had none. */
class GroupCalendarController extends Controller
{
    /** The entry this visitor just added, for the page to say so once and offer to take it back. */
    public const ADDED = 'group_calendar.added';

    public function __construct(private readonly CalendarItems $items) {}

    /** Every group the viewer is in, and what is their own. */
    public function mine(Request $request): Response
    {
        $viewer = $this->viewer();
        $groups = Group::query()
            ->whereIn('id', $viewer->groupMemberships()->select('group_id'))
            ->orderBy('name')->orderBy('id')->get();
        app(ViewerRelations::class)->warmRoles($viewer, $groups->modelKeys());

        return $this->page($request, $viewer, $groups, null);
    }

    public function show(Request $request, Group $group): Response|RedirectResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupCalendarAccess::canView($group, $viewer), 404);
        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.show', $group);
        }

        return $this->page($request, $viewer, new Collection([$group]), $group);
    }

    public function store(CalendarEntryRequest $request, Group $group, CreateCalendarEntry $create, SentOnce $once): RedirectResponse
    {
        $entry = $once->write($request, GroupCalendarEntry::class, fn (): GroupCalendarEntry => $create($this->viewer(), $group, $request->entry()));
        $request->session()->flash(self::ADDED, $entry->getKey());

        return $this->toWhereItWasSentFrom($request, $group);
    }

    /** Answered as an edit of the message is, for the talk to draw it again where it stands. */
    public function storeFromMessage(CalendarEntryRequest $request, Group $group, int $message, AddMessageToCalendar $add, ReplyReferences $replies): JsonResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupPlace::openSections($group, $viewer)['talk'], 404);
        $found = GroupMessage::query()->whereBelongsTo($group)->find($message);
        $found = ($found === null ? null : $add($viewer, $found->setRelation('group', $group), $request->entry()))
            ?? throw ValidationException::withMessages(['title' => __('Someone has deleted this message.')]);
        $found->load(GroupTalkMessages::WITH);

        return response()->json([
            // The row keeps the chips it was drawn with.
            'message' => GroupMessageSerializer::message($found, GroupTalkPermissions::for($group, $viewer), [], $replies->of($group, $found)),
            'version' => (int) $found->reactions_version,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(CalendarEntryRequest $request, Group $group, int $entry, UpdateCalendarEntry $update): RedirectResponse
    {
        $found = $group->calendarEntries()->find($entry)
            ?? throw ValidationException::withMessages(['title' => __('Someone has deleted this entry.')]);
        $update($this->viewer(), $found->setRelation('group', $group), $request->entry());

        return $this->toWhereItWasSentFrom($request, $group);
    }

    /** One already gone is what was asked for: a second press, or another member's, is no error. */
    public function delete(Request $request, Group $group, int $entry, DeleteCalendarEntry $delete): RedirectResponse
    {
        abort_unless(GroupCalendarAccess::canWrite($group, $this->viewer()), 404);
        $found = $group->calendarEntries()->find($entry);
        if ($found !== null) {
            $delete($this->viewer(), $found->setRelation('group', $group));
        }

        return $this->toWhereItWasSentFrom($request, $group);
    }

    /** Takes one day out of an entry that repeats. */
    public function skip(Request $request, Group $group, int $entry, SkipCalendarDay $skip): RedirectResponse
    {
        abort_unless(GroupCalendarAccess::canWrite($group, $this->viewer()), 404);
        $day = $request->validate(['day' => ['required', 'date_format:Y-m-d']])['day'];
        $found = $group->calendarEntries()->find($entry);
        if ($found !== null) {
            $skip($this->viewer(), $found->setRelation('group', $group), Carbon::parse($day));
        }

        return $this->toWhereItWasSentFrom($request, $group);
    }

    /** Changes one day of an entry that repeats, and leaves the others. */
    public function changeDay(CalendarEntryRequest $request, Group $group, int $entry, ChangeCalendarDay $change): RedirectResponse
    {
        $day = $request->validate(['day' => ['required', 'date_format:Y-m-d']])['day'];
        $found = $group->calendarEntries()->find($entry);
        if ($found === null || $change($this->viewer(), $found->setRelation('group', $group), Carbon::parse($day), $request->entry()) === null) {
            throw ValidationException::withMessages(['title' => __('Someone has deleted this entry.')]);
        }

        return $this->toWhereItWasSentFrom($request, $group);
    }

    /** @param  Collection<int, Group>  $groups  those whose calendars the viewer may read */
    private function page(Request $request, Member $viewer, Collection $groups, ?Group $group): Response
    {
        $window = CalendarWindow::of($request->query('month'), $request->query('day'));
        $own = $group === null ? $viewer : null;
        $items = ($this->items)($groups->modelKeys(), $window, $own);
        $added = $request->session()->get(self::ADDED);
        $added = is_int($added)
            ? GroupCalendarEntry::query()
                ->where(fn (Builder $q) => $q->whereIntegerInRaw('group_id', $groups->modelKeys())
                    ->when($own !== null, fn (Builder $or) => $or->orWhere('owner_id', $viewer->getKey())))
                ->find($added)
            : null;

        return Inertia::render('group/calendar/index', [
            'group' => $group === null ? null : GroupSerializer::summary($group),
            'groups' => $groups->map(fn (Group $one): array => [
                'id' => $one->getKey(),
                'name' => $one->name,
                'color' => $one->color?->value,
                'canWrite' => GroupCalendarAccess::canWrite($one, $viewer),
            ])->values()->all(),
            'canKeepOwn' => $own !== null && GroupCalendarAccess::canKeepOwn($viewer),
            'window' => CalendarSerializer::window($window),
            ...CalendarSerializer::items($items, OwnEventParts::of($viewer, $items['events'])),
            'cut' => $items['cut'],
            'added' => $added === null ? null : CalendarSerializer::entry($added, [$added->start_date->format('Y-m-d')]),
            ...($group === null ? [] : ['openSections' => GroupPlace::openSections($group, $viewer)]),
        ]);
    }

    /** To the weeks and the calendar the form was sent from. */
    private function toWhereItWasSentFrom(Request $request, Group $group): RedirectResponse
    {
        return redirect(SameOriginReferer::or($request, route('group.calendar.show', $group)), 303);
    }
}
