<?php

declare(strict_types=1);

namespace App\Features\Notifications;

use App\Auth\External\ExternalSignInOnly;
use App\Features\AiAccount\OwnerDisclosure;
use App\Features\GroupEvent\EventArrangementChange;
use App\Features\GroupEvent\Notifications\EventParticipationNews;
use App\Features\Profile\AdministratorEdits;
use App\Notifications\CommentReason;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Notifications\GroupEvent\EventPlaceGivenNotification;
use App\Notifications\GroupTodo\PutInChargeNotification;
use App\Support\LocalizedDate;
use Illuminate\Support\Str;

/**
 * Resolved server-side so both surfaces print one sentence from one source; an unknown kind still gets a
 * line rather than an empty row.
 */
final class NotificationKindLabel
{
    /** A row about a group names it; one whose group is gone, or about none, takes the sentence without. */
    public static function for(?string $kind, ?string $reason, ?string $actorName, ?string $groupName = null): string
    {
        if ($kind === EventArrangementsChangedNotification::KIND) {
            return self::eventArrangements($reason, $groupName);
        }

        $name = $actorName ?? __('%Withdrawn_member%');
        $cause = $reason === null ? null : CommentReason::tryFrom($reason);

        $inGroup = $groupName === null ? null : self::inGroup($kind, $reason, $cause, ['name' => $name, 'group' => $groupName]);
        if ($inGroup !== null) {
            return $inGroup;
        }

        return match ($kind) {
            'friend_requested' => __(':name sent you a %friend% request.', ['name' => $name]),
            'friend_request_accepted' => __(':name accepted your %friend% request.', ['name' => $name]),
            'direct_message_received' => __(':name sent you a message.', ['name' => $name]),
            'diary_commented' => $cause === CommentReason::Related
                ? __(':name commented on a %diary% you commented on.', ['name' => $name])
                : __(':name commented on your %diary%.', ['name' => $name]),
            'group_topic_commented' => match ($cause) {
                CommentReason::Related => __(':name commented on a %topic% you commented on.', ['name' => $name]),
                CommentReason::Group => __(':name commented on a %topic% in your %community%.', ['name' => $name]),
                default => __(':name commented on your %topic%.', ['name' => $name]),
            },
            'group_event_commented' => match ($cause) {
                CommentReason::Related => __(':name commented on an event you commented on.', ['name' => $name]),
                CommentReason::Group => __(':name commented on an event in your %community%.', ['name' => $name]),
                default => __(':name commented on your event.', ['name' => $name]),
            },
            'group_joined' => __(':name joined your %community%.', ['name' => $name]),
            'group_join_requested' => __(':name asked to join your %community%.', ['name' => $name]),
            'group_join_approved' => __('Your request to join a %community% was approved.'),
            'group_admin_transfer_requested' => __(':name asked you to take over a %community% administration.', ['name' => $name]),
            'group_sub_admin_appointed' => __(':name appointed you as a %community% sub-administrator.', ['name' => $name]),
            'diary_posted' => __(':name posted a new %diary%.', ['name' => $name]),
            'group_topic_posted' => __(':name posted a new %topic%.', ['name' => $name]),
            'group_event_posted' => __(':name posted a new event.', ['name' => $name]),
            EventPlaceGivenNotification::KIND => __('A place opened in an event you waited for, and you are taking part now.'),
            'group_talk_mention' => $cause === CommentReason::Reply
                ? __(':name replied to your message in %community% talk.', ['name' => $name])
                : __(':name mentioned you in a %community% talk message.', ['name' => $name]),
            'group_talk_new_message' => __(':name posted in %community% talk.', ['name' => $name]),
            'timeline_mentioned' => __(':name mentioned you in a %activity% post.', ['name' => $name]),
            'timeline_posted' => __(':name posted to the %activity%.', ['name' => $name]),
            'timeline_replied' => $cause === CommentReason::Related
                ? __(':name commented on a %activity% post you commented on.', ['name' => $name])
                : __(':name commented on your %activity% post.', ['name' => $name]),
            PutInChargeNotification::KIND => $reason === PutInChargeNotification::SEVERAL
                ? __(':name put you in charge of several to-dos.', ['name' => $name])
                : __(':name put you in charge of a to-do.', ['name' => $name]),
            default => __('New notification'),
        };
    }

    /** @param array{name: string, group: string} $names */
    private static function inGroup(?string $kind, ?string $reason, ?CommentReason $cause, array $names): ?string
    {
        return match ($kind) {
            'group_topic_commented' => match ($cause) {
                CommentReason::Related => __(':name commented on a %topic% you commented on in :group.', $names),
                CommentReason::Group => __(':name commented on a %topic% in :group.', $names),
                default => __(':name commented on your %topic% in :group.', $names),
            },
            'group_event_commented' => match ($cause) {
                CommentReason::Related => __(':name commented on an event you commented on in :group.', $names),
                CommentReason::Group => __(':name commented on an event in :group.', $names),
                default => __(':name commented on your event in :group.', $names),
            },
            'group_joined' => __(':name joined :group.', $names),
            'group_join_requested' => __(':name asked to join :group.', $names),
            'group_join_approved' => __('Your request to join :group was approved.', $names),
            'group_admin_transfer_requested' => __(':name asked you to take over the administration of :group.', $names),
            'group_sub_admin_appointed' => __(':name appointed you as a sub-administrator of :group.', $names),
            'group_topic_posted' => __(':name posted a new %topic% in :group.', $names),
            'group_event_posted' => __(':name posted a new event in :group.', $names),
            EventPlaceGivenNotification::KIND => __('A place opened in an event you waited for in :group, and you are taking part now.', $names),
            'group_talk_mention' => $cause === CommentReason::Reply
                ? __(':name replied to your message in the talk of :group.', $names)
                : __(':name mentioned you in the talk of :group.', $names),
            'group_talk_new_message' => __(':name posted in the talk of :group.', $names),
            PutInChargeNotification::KIND => $reason === PutInChargeNotification::SEVERAL
                ? __(':name put you in charge of several to-dos in :group.', $names)
                : __(':name put you in charge of a to-do in :group.', $names),
            default => null,
        };
    }

    /** Names nobody: it also reaches a participant on one side of a block with the member who made the change. */
    private static function eventArrangements(?string $reason, ?string $groupName): string
    {
        $change = $reason === null ? null : EventArrangementChange::tryFrom($reason);

        return $groupName === null
            ? match ($change) {
                EventArrangementChange::Date => __('The date or time of an event you joined has changed.'),
                EventArrangementChange::Place => __('The place of an event you joined has changed.'),
                default => __('The date and place of an event you joined have changed.'),
            }
        : match ($change) {
            EventArrangementChange::Date => __('The date or time of an event you joined in :group has changed.', ['group' => $groupName]),
            EventArrangementChange::Place => __('The place of an event you joined in :group has changed.', ['group' => $groupName]),
            default => __('The date and place of an event you joined in :group have changed.', ['group' => $groupName]),
        };
    }

    /** Never empty: EventParticipationRow removes a row that would be. */
    public static function eventParticipation(EventParticipationNews $news, ?string $actorName, ?string $groupName): string
    {
        $joined = count($news->joined);
        $canceled = count($news->canceled);
        $event = $groupName === null ? __('your event') : __('your event in :group', ['group' => $groupName]);

        if ($joined > 0 && $canceled > 0) {
            return __('Participants of :object: :joined joined, :canceled canceled.', ['object' => $event, 'joined' => $joined, 'canceled' => $canceled]);
        }

        $others = max($joined, $canceled) - 1;
        $names = ['name' => $actorName ?? __('%Withdrawn_member%'), 'object' => $event, 'count' => $others];
        if ($others === 0) {
            return $joined > 0
                ? __(':name joined :object.', $names)
                : __(':name canceled their participation in :object.', $names);
        }

        if ($joined > 0) {
            return $others === 1
                ? __(':name and 1 other joined :object.', $names)
                : __(':name and :count others joined :object.', $names);
        }

        return $others === 1
            ? __(':name and 1 other canceled their participation in :object.', $names)
            : __(':name and :count others canceled their participation in :object.', $names);
    }

    /** @param array<string, mixed> $data */
    public static function accountSecurity(array $data): string
    {
        $device = is_string($data['device'] ?? null) ? $data['device'] : __('Unknown device');
        $name = is_string($data['name'] ?? null) ? $data['name'] : '-';

        if (ExternalSignInOnly::inForce() && ($told = self::withoutPassword($data['reason'] ?? null, $name, $device)) !== null) {
            return $told.' '.(in_array($data['reason'] ?? null, ['joined_by_link', 'address_added'], true)
                ? __('Also secure the account you sign in with, and log out your other devices in the settings.')
                : __('If it was not you, secure the account you sign in with, then log out your other devices in the settings.'));
        }

        return match ($data['reason'] ?? null) {
            'new_login' => __('A new device (:device) logged in to your account. If it was not you, change your password.', ['device' => $device]),
            'new_login_external' => __('A new device (:device) logged in to your account. If it was not you, secure your :name account, then log that device out in the settings.', ['name' => $name, 'device' => $device]),
            'password_changed' => __('Your password was changed on :device. If it was not you, please ask whoever runs this site.', ['device' => $device]),
            'second_step_failed' => __('Someone entered your password on :device but did not pass the two-factor check. If it was not you, change your password.', ['device' => $device]),
            'second_step_failed_external' => __('Someone signed in with your :name account on :device but did not pass the two-factor check. If it was not you, secure that account. If you also have a password here, disconnect it in the settings.', ['name' => $name, 'device' => $device]),
            'external_connected_by_address' => __('Your :name account was connected, and it can sign you in. If it was not you, secure that account first, then change your password.', ['name' => $name]),
            'external_connected' => __('Your :name account was connected, and it can sign you in. If it was not you, change your password, which disconnects it.', ['name' => $name]),
            'app_added' => __('An authenticator app was added to your account. If it was not you, please ask whoever runs this site.'),
            'app_removed' => __('A two-factor authentication method was removed from your account.'),
            'passkey_added' => __('A passkey was added to your account. If it was not you, please ask whoever runs this site.'),
            'passkey_removed' => __('A passkey was removed from your account.'),
            'code_made' => __('A password reset code was made on :device. Any made before no longer works. If it was not you, change your password. This code then stops working too.', ['device' => $device]),
            'helper_asked' => __('You asked :name to help if you forget your password. If it was not you, remove them in the settings and change your password.', ['name' => $name]),
            'helper_agreed' => __(':name agreed to help if you forget your password.', ['name' => $name]),
            'helper_left' => __(':name no longer helps with your password.', ['name' => $name]),
            'helper_declined' => __(':name declined to help with your password.', ['name' => $name]),
            'help_approved_at_once' => __(':name confirmed that you asked for a new password (:device), and it could be set at once. If you did not, set another with your password reset code, or ask whoever runs this site.', ['name' => $name, 'device' => $device]),
            'help_wanted' => __(':name asks you to help if they forget their password. Open the settings to answer.', ['name' => $name]),
            'help_ended' => __('You were taken off the people who help if :name forgets their password.', ['name' => $name]),
            'help_approved' => __(':name confirmed that you asked for a new password (:device). If you did not, stop it now in the settings.', ['name' => $name, 'device' => $device]),
            'joined_by_link' => __(':name registered with the invite link you made for one person, and is now your %friend%. If you did not make one, end the %friend% link and change your password.', ['name' => $name]),
            'address_asked' => __('A confirmation link was sent to add an email address to your account. If it was not you, change your password.'),
            'address_added' => __('An email address was added to your account. If it was not you, change your password, and then the address in the settings.'),
            'codes_paused_external' => __('Authenticator app codes are paused after too many wrong ones, entered after a sign-in with your :name account. If it was not you, secure that account. If you also have a password here, disconnect it in the settings.', ['name' => $name]),
            'codes_paused' => __('Authenticator app codes are paused after too many wrong ones. If it was not you, change your password.'),
            default => __('New notification'),
        };
    }

    /** What happened alone, for those whose advice is about a password. */
    private static function withoutPassword(mixed $reason, string $name, string $device): ?string
    {
        return match ($reason) {
            'new_login', 'new_login_external' => __('A new device (:device) logged in to your account.', ['device' => $device]),
            'second_step_failed' => __('Someone entered your password on :device but did not pass the two-factor check.', ['device' => $device]),
            'second_step_failed_external' => __('Someone signed in with your :name account on :device but did not pass the two-factor check.', ['name' => $name, 'device' => $device]),
            'external_connected_by_address', 'external_connected' => __('Your :name account was connected, and it can sign you in.', ['name' => $name]),
            'joined_by_link' => __(':name registered with the invite link you made for one person, and is now your %friend%. If you did not make one, end the %friend% link.', ['name' => $name]),
            'address_asked' => __('A confirmation link was sent to add an email address to your account.'),
            'address_added' => __('An email address was added to your account. If it was not you, change the address in the settings.'),
            'codes_paused_external', 'codes_paused' => __('Authenticator app codes are paused after too many wrong ones.'),
            default => null,
        };
    }

    /** @param array<string, mixed> $data */
    public static function administratorNotice(array $data): string
    {
        return match ($data['reason'] ?? null) {
            'member_withdrew' => __(':name (ID :id) withdrew from the site.', ['name' => (string) ($data['name'] ?? ''), 'id' => (string) ($data['member_id'] ?? '')]),
            'seats_requested' => __('Someone could not register because no seat is left, and asks for more. Whoever runs the server can raise the number.'),
            default => __('New notification'),
        };
    }

    public static function aiOwnerShown(string $shownFrom): string
    {
        return __('From :date, your name is shown as the owner on your AI accounts\' profiles.', ['date' => LocalizedDate::date(OwnerDisclosure::day($shownFrom))]);
    }

    /**
     * Names no administrator: it is the site's act.
     *
     * @param  array<string, mixed>  $data
     */
    public static function profileEdited(array $data, ?string $account): string
    {
        $items = Str::limit(AdministratorEdits::names($data), 100, '…');

        return ($data['ai_account_id'] ?? null) === null
            ? __('An administrator changed your profile: :items', ['items' => $items])
            : __('An administrator changed the profile of your AI account :name: :items', ['name' => $account ?? __('%Withdrawn_member%'), 'items' => $items]);
    }

    /** A hidden reactor (a block between the two) leaves a sentence without a name. */
    public static function reaction(?string $reactableType, ?string $actorName, int $others, bool $hidden, ?string $groupName = null): string
    {
        $object = ($groupName === null ? null : self::objectInGroup($reactableType, $groupName)) ?? match ($reactableType) {
            'timelinePost' => __('your %activity% post'),
            'diary' => __('your %diary%'),
            'diaryComment' => __('your comment on a %diary%'),
            'groupTopic' => __('your %topic%'),
            'groupTopicComment' => __('your comment on a %topic%'),
            'groupEvent' => __('your event'),
            'groupEventComment' => __('your comment on an event'),
            'groupMessage' => __('your message in %community% talk'),
            default => __('your post'),
        };

        if ($hidden) {
            return __('Someone reacted to :object.', ['object' => $object]);
        }

        $name = $actorName ?? __('%Withdrawn_member%');

        return match (true) {
            $others === 0 => __(':name reacted to :object.', ['name' => $name, 'object' => $object]),
            $others === 1 => __(':name and 1 other reacted to :object.', ['name' => $name, 'object' => $object]),
            default => __(':name and :count others reacted to :object.', ['name' => $name, 'count' => $others, 'object' => $object]),
        };
    }

    private static function objectInGroup(?string $reactableType, string $groupName): ?string
    {
        return match ($reactableType) {
            'groupTopic' => __('your %topic% in :group', ['group' => $groupName]),
            'groupTopicComment' => __('your comment on a %topic% in :group', ['group' => $groupName]),
            'groupEvent' => __('your event in :group', ['group' => $groupName]),
            'groupEventComment' => __('your comment on an event in :group', ['group' => $groupName]),
            'groupMessage' => __('your message in the talk of :group', ['group' => $groupName]),
            default => null,
        };
    }
}
