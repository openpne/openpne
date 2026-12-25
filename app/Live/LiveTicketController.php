<?php

declare(strict_types=1);

namespace App\Live;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Support\Feature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Judges afresh what the member may hear of, and hands the hub's cookie to the browser. */
final class LiveTicketController extends Controller
{
    public function __invoke(Request $request, LiveHub $hub): JsonResponse
    {
        abort_unless(LiveHub::configured(), 404);

        $viewer = $this->viewer();
        $open = $request->integer('room');
        $group = $open > 0 && Feature::GroupTalk->enabled() ? Group::find($open) : null;
        $topics = $hub->topics($viewer, $group !== null && GroupTalkAccess::canView($group, $viewer) ? $open : null);

        return response()
            ->json(['topics' => $topics, 'expiresIn' => LiveHub::TICKET_SECONDS])
            ->withCookie($hub->cookie($viewer, $topics));
    }
}
