<?php

declare(strict_types=1);

namespace App\Notifications\Push;

use App\Features\Block\BlockLookup;
use App\Features\GroupEvent\Notifications\EventParticipationNews;
use App\Features\GroupEvent\Notifications\EventParticipationRow;
use App\Features\Member\MemberDisplayName;
use App\Features\Notifications\NotificationKindLabel;
use App\Features\Notifications\NotificationPreview;
use App\Features\Notifications\Queries\CountUnreadNotifications;
use App\Models\Member;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Notifications\GroupEvent\EventParticipationNotification;
use App\Notifications\GroupTodo\PutInChargeNotification;
use App\Notifications\Member\AdministratorNoticeNotification;
use App\Notifications\Member\ProfileEditedByAdministratorNotification;
use App\Support\PushDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Carries no catalog opt-in and no feature gate, and is built from scalars rather than models
 * (docs/internals/notifications.md, "Web push").
 */
final class WebPushNudge extends Notification implements ShouldQueue
{
    use Queueable;

    private const TAG = 'openpne-notifications';

    /** The kinds whose feed row is written whether or not the two have blocked each other. */
    private const TOLD_ACROSS_A_BLOCK = [
        EventArrangementsChangedNotification::KIND,
        'group_admin_transfer_requested',
        'group_sub_admin_appointed',
        PutInChargeNotification::KIND,
    ];

    /** At this length two names leave room for any sentence whatever they are written in, at twelve bytes a character. */
    private const SHORT_NAME_LENGTH = 64;

    /**
     * Must stay under the queue's retry_after, past which the job is handed out again mid-send and
     * every device that answered is pushed twice.
     */
    public int $timeout = 60;

    /** @param array<string, mixed> $data the feed row's data: a kind, a reason and entity ids, nothing hydrated */
    public function __construct(
        private readonly array $data,
        private readonly ?int $actorId,
    ) {}

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        return [WebPushChannel::class];
    }

    /**
     * Re-checked here rather than only in the listener: the queue may run this long after the feed
     * row, by which time the keys can be gone, the member can have paused delivery or been banned, or one of
     * the two can have blocked the other.
     */
    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return WebPushConfig::configured() && $notifiable->pushDelivery() === PushDelivery::Enabled
            && ! $notifiable->is_login_rejected
            && ! $this->isAcrossABlock($notifiable)
            // A joining taken back by now has left the row, and the tap would find nothing.
            && (($this->data['kind'] ?? null) !== EventParticipationNotification::KIND || EventParticipationRow::stillTells($notifiable, $this->data))
            && (($this->data['kind'] ?? null) !== PutInChargeNotification::KIND || PutInChargeNotification::stillTells($notifiable, $this->data));
    }

    private function isAcrossABlock(Member $notifiable): bool
    {
        if ($this->actorId === null || in_array($this->data['kind'] ?? null, self::TOLD_ACROSS_A_BLOCK, true)) {
            return false;
        }

        $actor = Member::find($this->actorId);

        return $actor !== null && BlockLookup::hasAnyBlockBetween($notifiable, $actor);
    }

    /**
     * The site's name is the notification's attribution line, which the device draws from the manifest;
     * putting it in the title printed it twice.
     */
    public function toWebPush(Member $notifiable): WebPushMessage
    {
        $kind = is_string($this->data['kind'] ?? null) ? $this->data['kind'] : null;
        $reason = is_string($this->data['reason'] ?? null) ? $this->data['reason'] : null;

        $preview = NotificationPreview::for($this->data, $notifiable);

        $actorName = $this->actorName();

        $message = (new WebPushPayload)
            ->title($this->label($kind, $reason, $actorName, $preview->groupName))
            ->icon(app_icon_url(192))
            ->tag(self::TAG)
            ->data([
                'url' => '/notifications',
                'unreadCount' => (new CountUnreadNotifications)($notifiable),
            ]);

        if (! $message->isWithinLimit()) {
            $message->title($this->label($kind, $reason, self::shortened($actorName), self::shortened($preview->groupName)));
        }

        $excerpt = $preview->excerpt();

        return $excerpt === null ? $message : $message->bodyWithinLimit($excerpt);
    }

    private function label(?string $kind, ?string $reason, ?string $actorName, ?string $groupName): string
    {
        return match ($kind) {
            EventParticipationNotification::KIND => NotificationKindLabel::eventParticipation(EventParticipationNews::fromRow($this->data), $actorName, $groupName),
            ProfileEditedByAdministratorNotification::KIND => NotificationKindLabel::profileEdited($this->data, $actorName),
            'account_security' => NotificationKindLabel::accountSecurity($this->data),
            AdministratorNoticeNotification::KIND => NotificationKindLabel::administratorNotice($this->data),
            default => NotificationKindLabel::for($kind, $reason, $actorName, $groupName),
        };
    }

    private static function shortened(?string $name): ?string
    {
        return $name === null || mb_strlen($name) <= self::SHORT_NAME_LENGTH ? $name : mb_substr($name, 0, self::SHORT_NAME_LENGTH - 1).'…';
    }

    private function actorName(): ?string
    {
        return $this->actorId === null ? null : MemberDisplayName::of(Member::find($this->actorId));
    }
}
