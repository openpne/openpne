<?php

namespace App\Notifications\Group;

use App\Features\Group\GroupMembership;
use App\Mail\Template\MailTemplate;
use App\Models\Group;
use App\Models\Member;
use App\Notifications\Concerns\GatedByFeature;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\FeatureNotification;
use App\Support\Feature;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * No per-member catalog kind: it answers what the member asked for, once
 * (docs/internals/notifications.md, "Gating flow"). Who approved is not named: the two may have blocked each other.
 */
class JoinRequestApprovedNotification extends Notification implements FeatureNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use Queueable;
    use RendersMailTemplate;

    /** A group deleted before delivery takes the notification with it. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Group $group) {}

    public static function feature(): Feature
    {
        return Feature::Group;
    }

    /** Not to someone who left or was removed while this was queued, nor to one who cannot sign in. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->featureShouldSend($notifiable, $channel)
            && $notifiable instanceof Member
            && ! $notifiable->is_login_rejected
            && GroupMembership::isMember($this->group, $notifiable);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->templateChannels(MailTemplate::GroupJoinApproved, ['database']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mailFromTemplate(MailTemplate::GroupJoinApproved, [
            'community' => ['name' => $this->group->name],
            'url' => route('group.show', ['group' => $this->group->getKey()]),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'group_join_approved',
            'group_id' => $this->group->getKey(),
        ];
    }
}
