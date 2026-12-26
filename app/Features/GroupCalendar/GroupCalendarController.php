<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar;

use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupCalendar\Actions\AddMessageToCalendar;
use App\Features\GroupCalendar\Actions\CreateCalendarEntry;
use App\Features\GroupCalendar\Actions\DeleteCalendarEntry;
use App\Features\GroupCalendar\Actions\SkipCalendarDay;
use App\Features\GroupCalendar\Actions\UpdateCalendarEntry;
use App\Features\GroupCalendar\Queries\CalendarItems;
use App\Features\GroupCalendar\Serializers\CalendarSerializer;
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
use App\Support\SurfaceResolver;
use App\Support\ViewerRelations;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The calendar of a group, and of every group a member is in. Modern only, as OpenPNE 3 had none. */
class GroupCalendarController extends Controller
{
    /** The entry this visitor just added, for the page to say so once and offer to take it back. */
    private const ADDED = 'group_calendar.added';

    public function __construct(private readonly CalendarItems $items) {}

    /** Every group the viewer is in. */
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

    public function store(CalendarEntryRequest $request, Group $group, CreateCalendarEntry $create): RedirectResponse
    {
        $entry = $create($this->viewer(), $group, $request->entry());
        $request->session()->flash(self::ADDED, $entry->getKey());

        return $this->toWhereItWasSentFrom($request, $group, $entry->start_date);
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
        $before = $found->start_date;
        $now = $update($this->viewer(), $found->setRelation('group', $group), $request->entry());

        return $this->toWhereItWasSentFrom($request, $group, $now === null || $now->start_date->isSameDay($before) ? null : $now->start_date);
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

    /** @param  Collection<int, Group>  $groups  those whose calendars the viewer may read */
    private function page(Request $request, Member $viewer, Collection $groups, ?Group $group): Response
    {
        $window = CalendarWindow::of($request->query('month'), $request->query('day'));
        $items = ($this->items)($groups->modelKeys(), $window);
        $added = $request->session()->get(self::ADDED);
        $added = is_int($added)
            ? GroupCalendarEntry::query()->whereIntegerInRaw('group_id', $groups->modelKeys())->find($added)
            : null;

        return Inertia::render('group/calendar/index', [
            'group' => $group === null ? null : GroupSerializer::summary($group),
            'groups' => $groups->map(fn (Group $one): array => [
                'id' => $one->getKey(),
                'name' => $one->name,
                'canWrite' => GroupCalendarAccess::canWrite($one, $viewer),
            ])->values()->all(),
            'window' => CalendarSerializer::window($window),
            ...CalendarSerializer::items($items),
            'cut' => $items['cut'],
            'added' => $added === null ? null : CalendarSerializer::entry($added, [$added->start_date->format('Y-m-d')]),
            ...($group === null ? [] : ['openSections' => GroupPlace::openSections($group, $viewer)]),
        ]);
    }

    /** To the weeks and the calendar the form was sent from, or to the month of `$day` where those weeks do not reach it. */
    private function toWhereItWasSentFrom(Request $request, Group $group, ?CarbonInterface $day = null): RedirectResponse
    {
        $page = SameOriginReferer::or($request, route('group.calendar.show', $group));
        [$path, $query] = [Str::before($page, '?'), []];
        // The group's own page changes an entry too, and stays.
        if ($day !== null && in_array($path, [route('group.calendar.show', $group), route('group.calendar.mine')], true)) {
            parse_str((string) parse_url($page, PHP_URL_QUERY), $query);
            $shown = CalendarWindow::of($query['month'] ?? null, $query['day'] ?? null);
            if (! $day->betweenIncluded($shown->from, $shown->to)) {
                $page = $path.'?day='.$day->format('Y-m-d');
            }
        }

        return redirect($page, 303);
    }
}
