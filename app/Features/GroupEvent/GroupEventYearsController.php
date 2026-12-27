<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Http\Controllers\Controller;
use App\Models\GroupEvent;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** An occasion held every year, seen year by year. Modern only. Linking changes no event's own words, so whoever may post one may do it. */
class GroupEventYearsController extends Controller
{
    public function show(Request $request, GroupEvent $event): Response|RedirectResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupEventAccess::canViewEvent($event, $viewer), 404);
        if ($event->group_event_series_id === null || SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.events.show', $event);
        }
        $open = GroupPlace::openSections($event->group, $viewer);

        return Inertia::render('group/event/years', [
            'group' => GroupSerializer::summary($event->group),
            'eventId' => $event->getKey(),
            'years' => EventYears::of($event, $open['talk']),
            'canLink' => GroupEventAccess::canPostEvent($event->group, $viewer),
            'openSections' => $open,
        ]);
    }

    public function store(Request $request, GroupEvent $event): RedirectResponse
    {
        abort_unless(GroupEventAccess::canViewEvent($event, $this->viewer()) && GroupEventAccess::canPostEvent($event->group, $this->viewer()), 404);
        $ids = $request->validate(['events' => ['required', 'array', 'max:200'], 'events.*' => ['integer']])['events'];
        EventYears::link($event, array_map(intval(...), $ids));

        return redirect()->route('group.events.years.show', $event, 303);
    }

    public function delete(GroupEvent $event): RedirectResponse
    {
        abort_unless(GroupEventAccess::canViewEvent($event, $this->viewer()) && GroupEventAccess::canPostEvent($event->group, $this->viewer()), 404);
        EventYears::unlink($event);

        return redirect()->route('group.events.show', $event, 303);
    }
}
