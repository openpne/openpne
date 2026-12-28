<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Features\Notifications\NotificationKindLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every feed kind's sentence, asserted in English — where the term defaults are identity, so a
 * wrong match arm reads as the wrong sentence instead of an equally plausible key.
 */
class NotificationKindLabelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->setLocale('en');
    }

    #[DataProvider('kinds')]
    public function test_a_kind_words_its_row(string $kind, ?string $reason, string $expected): void
    {
        $this->assertSame($expected, NotificationKindLabel::for($kind, $reason, 'Alice'));
    }

    /** @return array<string, array{string, ?string, string}> */
    public static function kinds(): array
    {
        return [
            'friend request' => ['friend_requested', null, 'Alice sent you a friend request.'],
            'friend request accepted' => ['friend_request_accepted', null, 'Alice accepted your friend request.'],
            'message' => ['direct_message_received', null, 'Alice sent you a message.'],
            'diary comment on mine' => ['diary_commented', 'reply', 'Alice commented on your diary.'],
            'diary comment on one I commented on' => ['diary_commented', 'related', 'Alice commented on a diary you commented on.'],
            'topic comment on mine' => ['group_topic_commented', 'reply', 'Alice commented on your topic.'],
            'topic comment on one I commented on' => ['group_topic_commented', 'related', 'Alice commented on a topic you commented on.'],
            'topic comment in my group' => ['group_topic_commented', 'group', 'Alice commented on a topic in your group.'],
            'event comment on mine' => ['group_event_commented', 'reply', 'Alice commented on your event.'],
            'event comment on one I commented on' => ['group_event_commented', 'related', 'Alice commented on an event you commented on.'],
            'event comment in my group' => ['group_event_commented', 'group', 'Alice commented on an event in your group.'],
            'community joined' => ['group_joined', null, 'Alice joined your group.'],
            'join requested' => ['group_join_requested', null, 'Alice asked to join your group.'],
            'admin transfer requested' => ['group_admin_transfer_requested', null, 'Alice asked you to take over a group administration.'],
            'join approved' => ['group_join_approved', null, 'Your request to join a group was approved.'],
            'sub-admin appointed' => ['group_sub_admin_appointed', null, 'Alice appointed you as a group sub-administrator.'],
            'new diary' => ['diary_posted', null, 'Alice posted a new diary.'],
            'new topic' => ['group_topic_posted', null, 'Alice posted a new topic.'],
            'new event' => ['group_event_posted', null, 'Alice posted a new event.'],
            'date or time of a joined event' => ['group_event_arrangements_changed', 'date', 'The date or time of an event you joined has changed.'],
            'place of a joined event' => ['group_event_arrangements_changed', 'place', 'The place of an event you joined has changed.'],
            'date and place of a joined event' => ['group_event_arrangements_changed', 'date_and_place', 'The date and place of an event you joined have changed.'],
            'put in charge of a to-do' => ['group_todo_put_in_charge', null, 'Alice put you in charge of a to-do.'],
            'put in charge of several to-dos' => ['group_todo_put_in_charge', 'several', 'Alice put you in charge of several to-dos.'],
            'talk mention' => ['group_talk_mention', null, 'Alice mentioned you in a group talk message.'],
            'talk reply' => ['group_talk_mention', 'reply', 'Alice replied to your message in group talk.'],
            'new talk message' => ['group_talk_new_message', null, 'Alice posted in group talk.'],
            'mention' => ['timeline_mentioned', null, 'Alice mentioned you in a timeline post.'],
            'new timeline post' => ['timeline_posted', null, 'Alice posted to the timeline.'],
            'reply on mine' => ['timeline_replied', 'reply', 'Alice commented on your timeline post.'],
            'reply on one I replied to' => ['timeline_replied', 'related', 'Alice commented on a timeline post you commented on.'],
        ];
    }

    #[DataProvider('groupKinds')]
    public function test_a_row_about_a_group_names_it(string $kind, ?string $reason, string $expected): void
    {
        $this->assertSame($expected, NotificationKindLabel::for($kind, $reason, 'Alice', 'Book club'));
    }

    /** @return array<string, array{string, ?string, string}> */
    public static function groupKinds(): array
    {
        return [
            'topic comment on mine' => ['group_topic_commented', 'reply', 'Alice commented on your topic in Book club.'],
            'topic comment on one I commented on' => ['group_topic_commented', 'related', 'Alice commented on a topic you commented on in Book club.'],
            'topic comment in my group' => ['group_topic_commented', 'group', 'Alice commented on a topic in Book club.'],
            'event comment on mine' => ['group_event_commented', 'reply', 'Alice commented on your event in Book club.'],
            'event comment on one I commented on' => ['group_event_commented', 'related', 'Alice commented on an event you commented on in Book club.'],
            'event comment in my group' => ['group_event_commented', 'group', 'Alice commented on an event in Book club.'],
            'community joined' => ['group_joined', null, 'Alice joined Book club.'],
            'join requested' => ['group_join_requested', null, 'Alice asked to join Book club.'],
            'admin transfer requested' => ['group_admin_transfer_requested', null, 'Alice asked you to take over the administration of Book club.'],
            'join approved' => ['group_join_approved', null, 'Your request to join Book club was approved.'],
            'sub-admin appointed' => ['group_sub_admin_appointed', null, 'Alice appointed you as a sub-administrator of Book club.'],
            'new topic' => ['group_topic_posted', null, 'Alice posted a new topic in Book club.'],
            'new event' => ['group_event_posted', null, 'Alice posted a new event in Book club.'],
            'date or time of a joined event' => ['group_event_arrangements_changed', 'date', 'The date or time of an event you joined in Book club has changed.'],
            'place of a joined event' => ['group_event_arrangements_changed', 'place', 'The place of an event you joined in Book club has changed.'],
            'date and place of a joined event' => ['group_event_arrangements_changed', 'date_and_place', 'The date and place of an event you joined in Book club have changed.'],
            'put in charge of a to-do' => ['group_todo_put_in_charge', null, 'Alice put you in charge of a to-do in Book club.'],
            'put in charge of several to-dos' => ['group_todo_put_in_charge', 'several', 'Alice put you in charge of several to-dos in Book club.'],
            'talk mention' => ['group_talk_mention', null, 'Alice mentioned you in the talk of Book club.'],
            'talk reply' => ['group_talk_mention', 'reply', 'Alice replied to your message in the talk of Book club.'],
            'new talk message' => ['group_talk_new_message', null, 'Alice posted in the talk of Book club.'],
        ];
    }

    public function test_a_reaction_names_the_group_of_what_it_was_left_on(): void
    {
        foreach ([
            'groupTopic' => 'Alice reacted to your topic in Book club.',
            'groupTopicComment' => 'Alice reacted to your comment on a topic in Book club.',
            'groupEvent' => 'Alice reacted to your event in Book club.',
            'groupEventComment' => 'Alice reacted to your comment on an event in Book club.',
            'groupMessage' => 'Alice reacted to your message in the talk of Book club.',
        ] as $type => $expected) {
            $this->assertSame($expected, NotificationKindLabel::reaction($type, 'Alice', 0, false, 'Book club'));
        }
    }

    /** Names are members' text: one that looks like a :placeholder is printed, not filled in. */
    public function test_a_name_holding_a_placeholder_is_printed_as_typed(): void
    {
        $this->assertSame(':group joined :name.', NotificationKindLabel::for('group_joined', null, ':group', ':name'));
    }

    /** A comment row written before its reason existed (or with an unrecognised one) reads as the direct case. */
    public function test_a_comment_without_a_reason_falls_back_to_the_direct_wording(): void
    {
        $this->assertSame('Alice commented on your diary.', NotificationKindLabel::for('diary_commented', null, 'Alice'));
        $this->assertSame('Alice commented on your topic.', NotificationKindLabel::for('group_topic_commented', 'whatever', 'Alice'));
        $this->assertSame('Alice commented on your event.', NotificationKindLabel::for('group_event_commented', null, 'Alice'));
    }

    public function test_an_unknown_kind_gets_the_generic_line(): void
    {
        $this->assertSame('New notification', NotificationKindLabel::for('from_a_newer_version', null, 'Alice'));
        $this->assertSame('New notification', NotificationKindLabel::for(null, null, 'Alice'));
    }

    public function test_a_withdrawn_actor_keeps_the_sentence(): void
    {
        $this->assertSame('Withdrawn member sent you a friend request.', NotificationKindLabel::for('friend_requested', null, null));
        $this->assertSame('Withdrawn member commented on a diary you commented on.', NotificationKindLabel::for('diary_commented', 'related', null));
    }

    public function test_the_japanese_wording_comes_from_the_dictionary(): void
    {
        $this->app->setLocale('ja');

        $this->assertSame('Aliceさんからフレンド申請が届いています。', NotificationKindLabel::for('friend_requested', null, 'Alice'));
        foreach (self::groupKinds() as $case => [$kind, $reason]) {
            $this->assertStringContainsString('「読書会」', NotificationKindLabel::for($kind, $reason, 'Alice', '読書会'), $case);
        }
    }
}
