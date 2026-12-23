<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Models\GroupMessage;
use App\Models\TimelinePost;
use App\Support\Feature;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * OpenPNE 3's `timeline/show/id/:id`, one address for every activity. The upgrade kept the ids and
 * split the rows: a community's activity became a message in its group's talk.
 */
class LegacyActivityController extends Controller
{
    public function __invoke(Request $request, string $activity): RedirectResponse
    {
        if (Feature::Timeline->enabled() && TimelinePost::query()->whereKey($activity)->exists()) {
            return redirect()->route('timeline.show', ['timelinePost' => $activity]);
        }

        $message = Feature::GroupTalk->enabled() ? GroupMessage::query()->with('group')->find($activity) : null;
        // Asked here too, so the redirect does not name the group of a message the viewer may not read.
        abort_unless($message !== null && GroupTalkAccess::canView($message->group, $request->user()), 404);

        return redirect()->route('group.talk.show', ['group' => $message->group_id, 'm' => $activity]);
    }
}
