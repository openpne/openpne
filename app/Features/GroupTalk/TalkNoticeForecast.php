<?php

declare(strict_types=1);

namespace App\Features\GroupTalk;

use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Notifications\Push\WebPushConfig;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\PushDelivery;
use App\Support\SiteMail;

/**
 * What would reach a member of the room if someone they have no block with wrote to it now, and what stops
 * the rest. Whether a mention or a reply arrives is the notification's own answer; only the reason is worked
 * out here. A member who reads the message first is told less than this says.
 */
final class TalkNoticeForecast
{
    public function __construct(private readonly MailTemplateService $templates) {}

    /** @return list<array{event: 'mention'|'reply'|'message', web: ?string, push: ?string, mail: ?string}> what stops each channel, null where it arrives */
    public function __invoke(Member $viewer, Group $group): array
    {
        $level = GroupTalkPermissions::notifyLevel($group, $viewer);
        $pushStop = $this->pushStop($viewer);
        $message = (new GroupMessage)->setRelation('group', $group);
        $someone = new Member;

        $forecast = [];
        foreach ([
            ['mention', NotificationKind::GroupTalkMention, MailTemplate::GroupTalkMentionNotified, new GroupTalkMentionedNotification($someone, $message)],
            ['reply', NotificationKind::GroupTalkReply, MailTemplate::GroupTalkReplyNotified, GroupTalkMentionedNotification::ofReply($someone, $message)],
            ['message', NotificationKind::GroupTalkNewMessage, MailTemplate::GroupTalkMessageNotified, null],
        ] as [$event, $kind, $template, $notification]) {
            $roomStop = match (true) {
                $level === TalkNotifyLevel::None => TalkNoticeStop::RoomNone,
                $level === TalkNotifyLevel::Mentions && $notification === null => TalkNoticeStop::RoomMentions,
                default => null,
            };
            $channels = match (true) {
                $roomStop !== null => [],
                $notification !== null => $notification->via($viewer),
                default => $this->broadcastChannels($viewer, $level),
            };

            $web = $roomStop ?? (in_array('database', $channels, true) ? null : TalkNoticeStop::Setting);
            $mail = match (true) {
                ! SiteMail::enabled() => TalkNoticeStop::NotOffered,
                $roomStop !== null => $roomStop,
                ! $viewer->isReachedByMail() => TalkNoticeStop::NoAddress,
                in_array('mail', $channels, true) => null,
                default => $this->templates->isEnabled($template) ? TalkNoticeStop::Setting : TalkNoticeStop::MailTemplate,
            };

            $forecast[] = [
                'event' => $event,
                'web' => $web?->value,
                // A push follows the in-app notice, and what stops that stops both.
                'push' => ($pushStop === TalkNoticeStop::NotOffered ? $pushStop : ($web ?? $pushStop))?->value,
                'mail' => $mail?->value,
            ];
        }

        return $forecast;
    }

    /** As BroadcastGroupMessagePosted decides for a whole room at once. @return list<string> */
    private function broadcastChannels(Member $viewer, ?TalkNotifyLevel $level): array
    {
        $kind = NotificationKind::GroupTalkNewMessage;

        return [
            ...($level === TalkNotifyLevel::All || $viewer->wantsNotification($kind, NotificationChannel::Web) ? ['database'] : []),
            ...($viewer->wantsNotification($kind, NotificationChannel::Mail) && $this->templates->isEnabled(MailTemplate::GroupTalkMessageNotified) ? ['mail'] : []),
        ];
    }

    private function pushStop(Member $viewer): ?TalkNoticeStop
    {
        return match (true) {
            ! WebPushConfig::configured() => TalkNoticeStop::NotOffered,
            $viewer->pushDelivery() !== PushDelivery::Enabled => TalkNoticeStop::PushPaused,
            ! $viewer->pushSubscriptions()->exists() => TalkNoticeStop::NoDevice,
            default => null,
        };
    }
}
