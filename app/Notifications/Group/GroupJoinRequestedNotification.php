<?php

namespace App\Notifications\Group;

use App\Features\Group\GroupMembership;
use App\Features\Group\Queries\GroupJoinNotificationRecipients;
use App\Features\Member\MemberDisplayName;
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
 * No per-member catalog kind and no per-group opt-out: the template toggle is the only switch
 * (docs/internals/notifications.md, "Gating flow").
 */
class GroupJoinRequestedNotification extends Notification implements FeatureNotification, ShouldQueue
{
    use GatedByFeature {
        shouldSend as private featureShouldSend;
    }
    use Queueable;
    use RendersMailTemplate;

    /** A group deleted before delivery takes the notification with it. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Group $group,
        public readonly Member $requester,
    ) {}

    public static function feature(): Feature
    {
        return Feature::Group;
    }

    /** A request withdrawn or answered while this was queued sends nothing, nor does one to a member the recipient query would no longer pick. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $this->featureShouldSend($notifiable, $channel)
            || ! $notifiable instanceof Member
            || ! GroupMembership::isPending($this->group, $this->requester)) {
            return false;
        }

        $admins = app(GroupJoinNotificationRecipients::class)->admins($this->group, $this->requester);

        return collect($admins)->contains(fn (Member $admin): bool => $admin->is($notifiable));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->templateChannels(MailTemplate::GroupJoinRequestNotice, ['database']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mailFromTemplate(MailTemplate::GroupJoinRequestNotice, [
            'member' => ['name' => MemberDisplayName::of($this->requester)],
            'community' => ['name' => $this->group->name],
            'url' => route('group.members.pending', ['group' => $this->group->getKey()]),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'group_join_requested',
            'group_id' => $this->group->getKey(),
            'requester_id' => $this->requester->getKey(),
        ];
    }
}
