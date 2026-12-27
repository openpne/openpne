<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Timeline\TimelineAccess;
use App\Models\GroupMessage;
use App\Models\TimelinePost;
use App\Models\UpgradeState;
use App\Support\Feature;
use App\Upgrade\Steps\GroupMessageUpgrade;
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
        $post = Feature::Timeline->enabled() ? TimelinePost::query()->find($activity) : null;
        // Asked before either redirect, which would tell that what the viewer may not read exists.
        if ($post !== null && TimelineAccess::canViewThread($request->user(), $post)) {
            return redirect()->route('timeline.show', ['timelinePost' => $activity]);
        }

        $message = Feature::GroupTalk->enabled() ? self::migratedMessage($activity) : null;
        abort_unless($message !== null && GroupTalkAccess::canView($message->group, $request->user()), 404);

        return redirect()->route('group.talk.show', ['group' => $message->group_id, 'm' => $activity]);
    }

    /**
     * Only a message the upgrade copied: on a site upgraded before IdSequenceCarryover existed, a
     * message written since can hold the id of a timeline activity.
     */
    private static function migratedMessage(string $id): ?GroupMessage
    {
        $copiedAt = UpgradeState::query()->where('step_key', class_basename(GroupMessageUpgrade::class))
            ->where('status', UpgradeState::STATUS_COMPLETED)->value('finished_at');

        return $copiedAt === null ? null : GroupMessage::query()->with('group')->where('created_at', '<=', $copiedAt)->find($id);
    }
}
