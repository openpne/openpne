<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Features\GroupEvent\EventArrangements;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateRenderer;
use App\Mail\Template\MailTemplateService;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\Auth\MemberCapacityRequestNotification;
use App\Notifications\Auth\RegistrationLinkNotification;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Notifications\CommentReason;
use App\Notifications\Diary\DiaryCommentedNotification;
use App\Notifications\Diary\DiaryPostedNotification;
use App\Notifications\DirectMessage\DirectMessageReceivedNotification;
use App\Notifications\Friend\FriendRequestAcceptedNotification;
use App\Notifications\Friend\FriendRequestedNotification;
use App\Notifications\Group\GroupJoinedNotification;
use App\Notifications\Group\GroupJoinRequestedNotification;
use App\Notifications\Group\JoinRequestApprovedNotification;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Notifications\GroupEvent\EventParticipationNotification;
use App\Notifications\GroupEvent\EventPlaceGivenNotification;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Notifications\GroupTalk\GroupTalkMessagePostedNotification;
use App\Notifications\GroupTopic\TopicCommentedNotification;
use App\Notifications\Member\EmailChangeConfirmationNotification;
use App\Notifications\Member\EmailChangedByOperatorNotification;
use App\Notifications\Member\EmailChangeNoticeNotification;
use App\Notifications\Member\ExternalAccountConnectedNotification;
use App\Notifications\Member\MfaCodesPausedNotification;
use App\Notifications\Member\MfaDisabledNotification;
use App\Notifications\Member\MfaEnabledNotification;
use App\Notifications\Member\MfaLoginCodesPausedNotification;
use App\Notifications\Member\NewBrowserLoginNotification;
use App\Notifications\Member\PasskeyRegisteredNotification;
use App\Notifications\Member\PasskeyRemovedNotification;
use App\Notifications\Member\PasswordChangedNotification;
use App\Notifications\Member\RegistrationCompletedNotification;
use App\Notifications\Member\SecondFactorUndoneNotification;
use App\Notifications\Member\SecondStepFailedNotification;
use App\Notifications\Member\WithdrawalAdminNotification;
use App\Notifications\Member\WithdrawalCompletedNotification;
use App\Notifications\Timeline\TimelineMentionedNotification;
use App\Notifications\Timeline\TimelinePostedNotification;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

/**
 * Strict rendering only exercises the paths the sample context reaches: a variable behind a false
 * `{% if %}`, an empty `{% for %}` or absorbed by `|default` is not checked.
 */
class MailTemplateDriftGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSnsSetting(SnsSettingKey::SnsName, 'My Group');
        $this->setSnsSetting(SnsSettingKey::AdminMailAddress, 'ops@example.test');
        $this->app->instance(MailTemplateService::class, new MailTemplateService(new MailTemplateRenderer(strictVariables: true)));
    }

    public function test_default_templates_reference_only_declared_variables(): void
    {
        $service = app(MailTemplateService::class);

        $rendered = 0;
        foreach (MailTemplate::cases() as $template) {
            foreach (['en', 'ja'] as $locale) {
                $service->render($template, $locale, $template->representativeContext());
                $rendered++;
            }
        }

        // Reached only if nothing above threw.
        $this->assertSame(count(MailTemplate::cases()) * 2, $rendered);
    }

    public function test_every_sendable_notification_delivers_its_body_variables(): void
    {
        $sender = Member::factory()->create(['name' => 'Sender']);
        $recipient = Member::factory()->create();
        $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey()]);
        $diary = Diary::factory()->create(['member_id' => $recipient->getKey()]);
        $comment = $diary->comments()->create(['member_id' => $sender->getKey(), 'number' => 1, 'body' => 'a comment']);
        $topic = GroupTopic::factory()->create(['member_id' => $recipient->getKey()]);
        $topicComment = $topic->comments()->create(['member_id' => $sender->getKey(), 'number' => 1, 'body' => 'a comment']);
        $group = Group::factory()->create();
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey()]);
        $post = TimelinePost::factory()->create(['member_id' => $sender->getKey()]);
        $talkMessage = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $sender->getKey()]);

        // One notification per sendable template; RegistrationLink carries an inviter name + message so the
        // conditional block that uses them is actually exercised.
        $notifications = [
            [new RegistrationLinkNotification('raw-token', 'en', inviterName: 'Inviter', message: 'Welcome'), new AnonymousNotifiable],
            [new ResetPasswordNotification('the-token', 'en'), $recipient],
            [new EmailChangeConfirmationNotification('the-token', (int) $recipient->getKey(), 'en'), new AnonymousNotifiable],
            [new EmailChangeNoticeNotification('new@example.test', 'cancel-token', 'en'), $recipient],
            [new EmailChangedByOperatorNotification('en'), new AnonymousNotifiable],
            [new FriendRequestedNotification($sender), $recipient],
            [new FriendRequestAcceptedNotification($sender), $recipient],
            [new DirectMessageReceivedNotification($sender, $message), $recipient],
            [new DiaryCommentedNotification($sender, $diary, $comment, CommentReason::Reply), $recipient],
            [new DiaryPostedNotification($diary, $sender, ['mail']), $recipient],
            [new TopicCommentedNotification($sender, $topic, $topicComment, CommentReason::Reply), $recipient],
            [new EventArrangementsChangedNotification($event, (int) $sender->getKey(), EventArrangements::of($event), ['mail']), $recipient],
            [new EventParticipationNotification((int) $event->getKey(), (int) $sender->getKey(), true), $recipient],
            [new EventPlaceGivenNotification((int) $event->getKey()), $recipient],
            [new GroupJoinedNotification($group, $sender), $recipient],
            [new GroupJoinRequestedNotification($group, $sender), $recipient],
            [new JoinRequestApprovedNotification($group, $sender), $recipient],
            [new RegistrationCompletedNotification('en'), $recipient],
            [new WithdrawalCompletedNotification('Sender', 'en'), new AnonymousNotifiable],
            [new WithdrawalAdminNotification('Sender', 'sender@example.test', (int) $sender->getKey(), 'en'), new AnonymousNotifiable],
            [new MemberCapacityRequestNotification('sns.example.test', 'en'), new AnonymousNotifiable],
            [new PasswordChangedNotification('en'), $recipient],
            [new MfaEnabledNotification('the-token', 'en'), $recipient],
            [new MfaDisabledNotification('en'), $recipient],
            [new PasskeyRegisteredNotification('the-token', 'en'), $recipient],
            [new PasskeyRemovedNotification('en'), $recipient],
            [new ExternalAccountConnectedNotification('Google', 'en'), $recipient],
            [new SecondFactorUndoneNotification('en'), $recipient],
            [new MfaCodesPausedNotification('en'), $recipient],
            [new MfaLoginCodesPausedNotification('en'), $recipient],
            [new NewBrowserLoginNotification(0, null, 'en'), $recipient],
            [new SecondStepFailedNotification(0, 'Chrome (Windows)', 'en'), $recipient],
            [new GroupTalkMentionedNotification($sender, $talkMessage), $recipient],
            [GroupTalkMentionedNotification::ofReply($sender, $talkMessage), $recipient],
            [new GroupTalkMessagePostedNotification($sender, $talkMessage, ['mail']), $recipient],
            [new TimelineMentionedNotification($sender, $post), $recipient],
            [new TimelinePostedNotification($post, $sender, ['mail']), $recipient],
        ];

        $this->assertCount(count(MailTemplate::sendable()), $notifications, 'one guarded notification per sendable template');

        foreach ($notifications as [$notification, $notifiable]) {
            // Throws under strict rendering if the notification's real context omits a variable its default
            // body/subject uses.
            $this->assertInstanceOf(MailMessage::class, $notification->toMail($notifiable));
        }
    }
}
