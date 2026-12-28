<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Notifications\NotificationPreview;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\Todo;
use App\Models\TodoList;
use App\Support\LocalizedDate;
use App\Support\ViewerRelations;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationPreviewTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: Closure(Member): array{0: array<string, mixed>, 1: string}}> */
    public static function kinds(): array
    {
        return [
            'diary_posted' => [fn (Member $recipient): array => [
                ['kind' => 'diary_posted', 'diary_id' => Diary::factory()->create(['title' => 'Lunch', 'body' => "First\nSecond"])->getKey()],
                "Lunch\nFirst Second",
            ]],
            'diary_commented' => [fn (Member $recipient): array => [
                ['kind' => 'diary_commented', 'comment_id' => DiaryComment::factory()->create(['body' => 'Looks good'])->getKey()],
                'Looks good',
            ]],
            'direct_message_received' => [function (Member $recipient): array {
                $message = DirectMessage::factory()->create(['body' => 'See you']);
                $message->recipients()->create(['recipient_id' => $recipient->getKey()]);

                return [['kind' => 'direct_message_received', 'direct_message_id' => $message->getKey()], 'See you'];
            }],
            'group_talk_mention' => [fn (Member $recipient): array => [
                ['kind' => 'group_talk_mention', 'message_id' => GroupMessage::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey(), 'body' => 'Ping'])->getKey()],
                'Ping',
            ]],
            'group_talk_new_message' => [fn (Member $recipient): array => [
                ['kind' => 'group_talk_new_message', 'message_id' => GroupMessage::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey(), 'body' => 'Hello room'])->getKey()],
                'Hello room',
            ]],
            'group_topic_posted' => [fn (Member $recipient): array => [
                ['kind' => 'group_topic_posted', 'topic_id' => GroupTopic::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey(), 'name' => 'Agenda', 'body' => 'Items'])->getKey()],
                "Agenda\nItems",
            ]],
            'group_event_posted' => [fn (Member $recipient): array => [
                ['kind' => 'group_event_posted', 'event_id' => GroupEvent::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey(), 'name' => 'Meetup', 'body' => 'At noon'])->getKey()],
                "Meetup\nAt noon",
            ]],
            'group_event_arrangements_changed' => [fn (Member $recipient): array => [
                ['kind' => 'group_event_arrangements_changed', 'event_id' => GroupEvent::factory()->create([
                    'group_id' => self::joinedGroup($recipient)->getKey(), 'name' => 'Meetup', 'body' => 'At noon', 'open_date' => '2026-05-10', 'open_date_comment' => '19:00-', 'area' => 'Shibuya',
                ])->getKey()],
                "Meetup\n".LocalizedDate::date(CarbonImmutable::parse('2026-05-10'))." 19:00-\nShibuya",
            ]],
            'group_todo_put_in_charge' => [fn (Member $recipient): array => [
                ['kind' => 'group_todo_put_in_charge', 'todo_id' => Todo::factory()->create([
                    'todo_list_id' => TodoList::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey()])->getKey(), 'title' => 'Book the hall', 'due_date' => '2027-01-09',
                ])->getKey()],
                "Book the hall\n".__('Due: :date', ['date' => LocalizedDate::date(CarbonImmutable::parse('2027-01-09'))]),
            ]],
            'group_event_place_given' => [fn (Member $recipient): array => [
                ['kind' => 'group_event_place_given', 'event_id' => GroupEvent::factory()->create([
                    'group_id' => self::joinedGroup($recipient)->getKey(), 'name' => 'Meetup', 'open_date' => '2026-05-10', 'open_date_comment' => '19:00-', 'area' => 'Shibuya',
                ])->getKey()],
                "Meetup\n".LocalizedDate::date(CarbonImmutable::parse('2026-05-10'))." 19:00-\nShibuya",
            ]],
            'group_topic_commented' => [function (Member $recipient): array {
                $topic = GroupTopic::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey()]);

                return [
                    ['kind' => 'group_topic_commented', 'comment_id' => GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'body' => 'Agreed'])->getKey()],
                    'Agreed',
                ];
            }],
            'group_event_commented' => [function (Member $recipient): array {
                $event = GroupEvent::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey()]);

                return [
                    ['kind' => 'group_event_commented', 'comment_id' => GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'body' => 'Coming'])->getKey()],
                    'Coming',
                ];
            }],
            'timeline_posted' => [fn (Member $recipient): array => [
                ['kind' => 'timeline_posted', 'post_id' => TimelinePost::factory()->create(['body' => 'Out now'])->getKey()],
                'Out now',
            ]],
            'timeline_mentioned' => [fn (Member $recipient): array => [
                ['kind' => 'timeline_mentioned', 'post_id' => TimelinePost::factory()->create(['body' => 'Hi you'])->getKey()],
                'Hi you',
            ]],
            'timeline_replied' => [fn (Member $recipient): array => [
                ['kind' => 'timeline_replied', 'post_id' => TimelinePost::factory()->replyTo(TimelinePost::factory()->create())->create(['body' => 'Same here'])->getKey()],
                'Same here',
            ]],
            'reaction on a timeline post' => [fn (Member $recipient): array => [
                self::reactionOn('timelinePost', TimelinePost::factory()->create(['member_id' => $recipient->getKey(), 'body' => 'My post'])),
                'My post',
            ]],
            'reaction on a diary' => [fn (Member $recipient): array => [
                self::reactionOn('diary', Diary::factory()->private()->create(['member_id' => $recipient->getKey(), 'title' => 'Mine', 'body' => 'Own words'])),
                "Mine\nOwn words",
            ]],
            'reaction on a diary comment' => [fn (Member $recipient): array => [
                self::reactionOn('diaryComment', DiaryComment::factory()->create(['member_id' => $recipient->getKey(), 'body' => 'My comment'])),
                'My comment',
            ]],
            'reaction on a topic' => [fn (Member $recipient): array => [
                self::reactionOn('groupTopic', GroupTopic::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey(), 'name' => 'Agenda', 'body' => 'Items'])),
                "Agenda\nItems",
            ]],
            'reaction on a topic comment' => [fn (Member $recipient): array => [
                self::reactionOn('groupTopicComment', GroupTopicComment::factory()->create(['group_topic_id' => GroupTopic::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey()])->getKey(), 'body' => 'Agreed'])),
                'Agreed',
            ]],
            'reaction on an event' => [fn (Member $recipient): array => [
                self::reactionOn('groupEvent', GroupEvent::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey(), 'name' => 'Meetup', 'body' => 'At noon'])),
                "Meetup\nAt noon",
            ]],
            'reaction on an event comment' => [fn (Member $recipient): array => [
                self::reactionOn('groupEventComment', GroupEventComment::factory()->create(['group_event_id' => GroupEvent::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey()])->getKey(), 'body' => 'Coming'])),
                'Coming',
            ]],
            'reaction on a talk message' => [fn (Member $recipient): array => [
                self::reactionOn('groupMessage', GroupMessage::factory()->create(['group_id' => self::joinedGroup($recipient)->getKey(), 'body' => 'Hello room'])),
                'Hello room',
            ]],
        ];
    }

    /** @param Closure(Member): array{0: array<string, mixed>, 1: string} $scenario */
    #[DataProvider('kinds')]
    public function test_every_kind_with_content_previews_it(Closure $scenario): void
    {
        $recipient = Member::factory()->create();
        [$data, $expected] = $scenario($recipient);

        $this->assertSame($expected, NotificationPreview::for($data, $recipient)->excerpt());
    }

    /** @return array<string, array{0: Closure(Member): array<string, mixed>}> */
    public static function hiddenKinds(): array
    {
        return [
            'diary_commented on a private diary' => [fn (Member $recipient): array => [
                'kind' => 'diary_commented',
                'comment_id' => DiaryComment::factory()->create(['diary_id' => Diary::factory()->private()->create()->getKey()])->getKey(),
            ]],
            'direct_message_received without a receipt for the recipient' => [function (Member $recipient): array {
                $message = DirectMessage::factory()->create(['body' => 'Not yours']);
                $message->recipients()->create(['recipient_id' => Member::factory()->create()->getKey()]);

                return ['kind' => 'direct_message_received', 'direct_message_id' => $message->getKey()];
            }],
            'group_talk_new_message in a members-only room' => [fn (Member $recipient): array => [
                'kind' => 'group_talk_new_message',
                'message_id' => GroupMessage::factory()->create(['group_id' => self::closedGroup()->getKey()])->getKey(),
            ]],
            'group_topic_posted on a members-only board' => [fn (Member $recipient): array => [
                'kind' => 'group_topic_posted',
                'topic_id' => GroupTopic::factory()->create(['group_id' => self::closedGroup()->getKey()])->getKey(),
            ]],
            'group_event_posted on a members-only board' => [fn (Member $recipient): array => [
                'kind' => 'group_event_posted',
                'event_id' => GroupEvent::factory()->create(['group_id' => self::closedGroup()->getKey()])->getKey(),
            ]],
            'group_topic_commented on a members-only board' => [fn (Member $recipient): array => [
                'kind' => 'group_topic_commented',
                'comment_id' => GroupTopicComment::factory()->create(['group_topic_id' => GroupTopic::factory()->create(['group_id' => self::closedGroup()->getKey()])->getKey()])->getKey(),
            ]],
            'group_event_commented on a members-only board' => [fn (Member $recipient): array => [
                'kind' => 'group_event_commented',
                'comment_id' => GroupEventComment::factory()->create(['group_event_id' => GroupEvent::factory()->create(['group_id' => self::closedGroup()->getKey()])->getKey()])->getKey(),
            ]],
            'timeline_posted privately' => [fn (Member $recipient): array => [
                'kind' => 'timeline_posted',
                'post_id' => TimelinePost::factory()->create(['visibility' => Visibility::Private])->getKey(),
            ]],
            'timeline_mentioned privately' => [fn (Member $recipient): array => [
                'kind' => 'timeline_mentioned',
                'post_id' => TimelinePost::factory()->create(['visibility' => Visibility::Private])->getKey(),
            ]],
            'diary_posted for friends of someone who is none' => [fn (Member $recipient): array => [
                'kind' => 'diary_posted',
                'diary_id' => Diary::factory()->create(['visibility' => Visibility::Friends])->getKey(),
            ]],
            'diary_posted by an author who has blocked the recipient since' => [function (Member $recipient): array {
                $diary = Diary::factory()->create();
                DB::table('member_blocks')->insert(['blocker_id' => $diary->member_id, 'blocked_id' => $recipient->getKey(), 'created_at' => now()]);

                return ['kind' => 'diary_posted', 'diary_id' => $diary->getKey()];
            }],
            'direct_message_received that the recipient has thrown away' => [function (Member $recipient): array {
                $message = DirectMessage::factory()->create(['body' => 'Thrown away']);
                $message->recipients()->create(['recipient_id' => $recipient->getKey()])->forceFill(['recipient_deleted_at' => now()])->save();

                return ['kind' => 'direct_message_received', 'direct_message_id' => $message->getKey()];
            }],
            'group_talk_mention in a members-only room' => [fn (Member $recipient): array => [
                'kind' => 'group_talk_mention',
                'message_id' => GroupMessage::factory()->create(['group_id' => self::closedGroup()->getKey()])->getKey(),
            ]],
            'reaction on a topic comment in a members-only group the author has left' => [fn (Member $recipient): array => self::reactionOn(
                'groupTopicComment',
                GroupTopicComment::factory()->create([
                    'member_id' => $recipient->getKey(),
                    'group_topic_id' => GroupTopic::factory()->create(['group_id' => self::closedGroup()->getKey()])->getKey(),
                ]),
            )],
            'reaction on a comment under a diary made private since' => [fn (Member $recipient): array => self::reactionOn(
                'diaryComment',
                DiaryComment::factory()->create(['member_id' => $recipient->getKey(), 'diary_id' => Diary::factory()->private()->create()->getKey()]),
            )],
            'timeline_replied by the recipient under a root whose author has blocked them since' => [function (Member $recipient): array {
                $root = TimelinePost::factory()->create();
                $reply = TimelinePost::factory()->replyTo($root)->create(['member_id' => $recipient->getKey()]);
                DB::table('member_blocks')->insert(['blocker_id' => $root->member_id, 'blocked_id' => $recipient->getKey(), 'created_at' => now()]);

                return ['kind' => 'timeline_replied', 'post_id' => $reply->getKey()];
            }],
            'timeline_replied under a private root' => [fn (Member $recipient): array => [
                'kind' => 'timeline_replied',
                'post_id' => TimelinePost::factory()->replyTo(TimelinePost::factory()->create(['visibility' => Visibility::Private]))->create()->getKey(),
            ]],
        ];
    }

    /** @param Closure(Member): array<string, mixed> $scenario */
    #[DataProvider('hiddenKinds')]
    public function test_content_the_recipient_may_not_read_is_not_quoted(Closure $scenario): void
    {
        $recipient = Member::factory()->create();
        $data = $scenario($recipient);

        $this->assertNull(NotificationPreview::for($data, $recipient)->excerpt());
    }

    /** A page's rows are judged together, and each has to come out as it does on its own. */
    public function test_rows_read_together_keep_what_each_may_and_may_not_quote(): void
    {
        $recipient = Member::factory()->create();
        $rows = [];
        $expected = [];
        foreach (self::kinds() as $name => [$scenario]) {
            [$rows[$name], $expected[$name]] = $scenario($recipient);
        }
        foreach (self::hiddenKinds() as $name => [$scenario]) {
            $rows[$name] = $scenario($recipient);
            $expected[$name] = null;
        }

        $this->assertSame($expected, array_map(
            static fn (NotificationPreview $preview): ?string => $preview->excerpt(),
            NotificationPreview::forMany($rows, $recipient),
        ));
    }

    public function test_a_row_about_a_group_names_it_until_the_group_is_gone(): void
    {
        $recipient = Member::factory()->create();
        $group = self::closedGroup();
        $group->update(['name' => 'Book club']);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey()]);
        $comment = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey()]);
        $rows = [
            'comment, whose data carries no group' => ['kind' => 'group_topic_commented', 'topic_id' => $topic->getKey(), 'comment_id' => $comment->getKey()],
            'a comment deleted since' => ['kind' => 'group_topic_commented', 'topic_id' => $topic->getKey(), 'comment_id' => 999],
            'an event comment deleted since' => ['kind' => 'group_event_commented', 'event_id' => GroupEvent::factory()->create(['group_id' => $group->getKey()])->getKey(), 'comment_id' => 999],
            'a reaction to a comment deleted since' => ['kind' => 'reaction_received', 'reactable_type' => 'groupTopicComment', 'reactable_id' => 999, 'topic_id' => $topic->getKey()],
            'a talk message deleted since' => ['kind' => 'group_talk_new_message', 'group_id' => $group->getKey(), 'message_id' => 999],
            'the group itself' => ['kind' => 'group_joined', 'group_id' => $group->getKey(), 'new_member_id' => 1],
            'no group' => ['kind' => 'friend_requested', 'requester_id' => 1],
        ];
        $names = static fn (): array => array_map(
            static fn (NotificationPreview $preview): ?string => $preview->groupName,
            array_values(NotificationPreview::forMany($rows, $recipient)),
        );

        $this->assertSame([...array_fill(0, 6, 'Book club'), null], $names());

        $group->delete();

        $this->assertSame(array_fill(0, 7, null), $names());
    }

    public function test_the_queries_do_not_grow_with_the_rows(): void
    {
        $recipient = Member::factory()->create();
        $page = static function (int $times) use ($recipient): array {
            $rows = [];
            foreach (range(1, $times) as $ignored) {
                foreach ([...self::kinds(), ...self::hiddenKinds()] as [$scenario]) {
                    $made = $scenario($recipient);
                    $rows[] = $made[0] ?? $made;
                }
                $rows[] = ['kind' => 'group_topic_commented', 'topic_id' => GroupTopic::factory()->create()->getKey(), 'comment_id' => 999];
                $rows[] = ['kind' => 'group_event_commented', 'event_id' => GroupEvent::factory()->create()->getKey(), 'comment_id' => 999];
            }

            return $rows;
        };
        $queriesFor = function (array $rows) use ($recipient): int {
            ViewerRelations::flush();
            DB::flushQueryLog();
            DB::enableQueryLog();
            NotificationPreview::forMany($rows, $recipient);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->assertSame($queriesFor($page(1)), $queriesFor($page(3)));
    }

    public function test_a_missing_or_malformed_id_previews_nothing(): void
    {
        $recipient = Member::factory()->create();

        $this->assertNull(NotificationPreview::for(['kind' => 'diary_posted'], $recipient)->excerpt());
        $this->assertNull(NotificationPreview::for(['kind' => 'diary_posted', 'diary_id' => 'abc'], $recipient)->excerpt());
    }

    /** @return array<string, mixed> */
    private static function reactionOn(string $type, Model $content): array
    {
        return ['kind' => 'reaction_received', 'reactable_type' => $type, 'reactable_id' => $content->getKey()];
    }

    private static function closedGroup(): Group
    {
        return Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
    }

    private static function joinedGroup(Member $member): Group
    {
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        return $group;
    }
}
