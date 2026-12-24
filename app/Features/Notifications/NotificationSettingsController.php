<?php

namespace App\Features\Notifications;

use App\Features\GroupTalk\Queries\TalkNotifyExceptions;
use App\Features\Member\MemberConfigCategory;
use App\Features\Notifications\Serializers\NotificationSettingsSerializer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\UpdateNotificationSettingsRequest;
use App\Notifications\Push\WebPushConfig;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\PushDelivery;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Classic renders through MemberConfigController::show, but the save for both surfaces is here. */
class NotificationSettingsController extends Controller
{
    public function edit(TalkNotifyExceptions $talkRooms): Response
    {
        return Inertia::render('member/config/notifications', [
            'form' => NotificationSettingsSerializer::form($this->viewer()),
            // The rooms with a choice of their own, shown beside the catalog toggles those are
            // exceptions to (docs/internals/group-talk.md, "One room's notifications").
            'talkRooms' => $talkRooms($this->viewer()),
            // Deliberately not called `push`: Inertia merges page props over the shared ones, so a
            // top-level `push` here would replace the shared VAPID key this page needs to subscribe.
            'pushSettings' => ['enabled' => $this->viewer()->pushDelivery() === PushDelivery::Enabled],
        ]);
    }

    public function update(UpdateNotificationSettingsRequest $request): RedirectResponse
    {
        $viewer = $this->viewer();

        foreach ($request->validated('settings') as $kindValue => $channels) {
            $kind = NotificationKind::from($kindValue);
            foreach ($channels as $channelValue => $enabled) {
                $channel = NotificationChannel::from($channelValue);
                // Turning a broad kind off while its friends-only variant is hidden is the "Do not notify"
                // choice, so the variant goes off with it instead of returning with the friend unit.
                if (! $enabled && $viewer->wantsNotification($kind, $channel)) {
                    foreach ($kind->hiddenVariants() as $variant) {
                        $viewer->setNotificationSetting($variant, $channel, false);
                    }
                }
                $viewer->setNotificationSetting($kind, $channel, (bool) $enabled);
            }
        }

        return SurfaceResolver::resolve($request, 'member') === SurfaceResolver::MODERN
            ? redirect()->route('member.config.notifications.edit')
            : redirect()
                ->route('member.config', ['category' => MemberConfigCategory::Notification->value])
                ->with('status', __('Settings updated.'));
    }

    /**
     * Its own POST, like every other member-config section, so pausing push never rewrites a catalog
     * opt-in.
     */
    public function updatePush(Request $request): RedirectResponse
    {
        abort_unless(WebPushConfig::configured(), 404);

        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        $this->viewer()->setPushDelivery($enabled ? PushDelivery::Enabled : PushDelivery::Disabled);

        return redirect()->route('member.config.notifications.edit');
    }
}
