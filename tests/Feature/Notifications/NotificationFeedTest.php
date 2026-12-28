<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\DirectMessage\DirectMessageReceivedNotification;
use App\Notifications\Friend\FriendRequestedNotification;
use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Support\Stream\StreamCursor;
use App\Support\ViewerRelations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PinsOrderBy;
use Tests\TestCase;

class NotificationFeedTest extends TestCase
{
    use PinsOrderBy;
    use RefreshDatabase;

    public function test_feed_lists_own_notifications_newest_first_with_hydrated_actors(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $older = $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()], createdAt: now()->subHour());
        $newer = $this->seedRow($viewer, 'direct_message_received', ['sender_id' => $actor->getKey(), 'direct_message_id' => 12], createdAt: now());

        $this->actingOnModern($viewer)->get('/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('notifications/index')
                ->where('feed.data.0.id', $newer->getKey())
                ->where('feed.data.0.kind', 'direct_message_received')
                ->where('feed.data.0.label', __(':name sent you a message.', ['name' => $actor->name]))
                ->where('feed.data.0.read', false)
                ->where('feed.data.0.actor.name', $actor->name)
                ->where('feed.data.1.id', $older->getKey())
                ->has('feed.data', 2)
                ->missing('feed.meta'),
            );
    }

    public function test_a_row_names_the_group_and_quotes_the_post_only_while_the_reader_may_open_it(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        $group = Group::factory()->create(['name' => 'Book club', 'topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'name' => 'Agenda', 'body' => 'Members only words']);
        $this->seedRow($viewer, 'group_topic_posted', ['author_id' => $author->getKey(), 'topic_id' => $topic->getKey(), 'group_id' => $group->getKey()]);
        $label = static fn (): string => __(':name posted a new %topic% in :group.', ['name' => $author->name, 'group' => 'Book club']);

        $this->actingOnModern($viewer)->get('/notifications')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('feed.data.0.label', $label())
            ->where('feed.data.0.excerpt', "Agenda\nMembers only words"));

        GroupMember::query()->where('group_id', $group->getKey())->delete();
        ViewerRelations::flush();

        $this->actingOnModern($viewer)->get('/notifications')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('feed.data.0.label', $label())
                ->where('feed.data.0.excerpt', null))
            ->assertDontSee('Members only words')
            ->assertDontSee('Agenda');
    }

    public function test_a_row_whose_data_is_no_object_leaves_the_page_standing(): void
    {
        $viewer = Member::factory()->create();
        $row = $this->seedRow($viewer, 'friend_requested', ['requester_id' => 1]);
        DB::table('notifications')->where('id', $row->getKey())->update(['data' => 'null']);

        $this->actingOnModern($viewer)->get('/notifications')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('feed.data.0.label', __('New notification'))
                ->where('feed.data.0.excerpt', null));
    }

    public function test_a_deleted_post_is_not_quoted(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'title' => 'Lunch', 'body' => 'Curry']);
        $this->seedRow($viewer, 'diary_posted', ['author_id' => $author->getKey(), 'diary_id' => $diary->getKey()]);

        $this->actingOnModern($viewer)->get('/notifications')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('feed.data.0.excerpt', "Lunch\nCurry"));

        $diary->delete();

        $this->actingOnModern($viewer)->get('/notifications')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('feed.data.0.excerpt', null))
            ->assertDontSee('Curry');
    }

    public function test_each_row_names_the_kind_of_what_it_points_at_and_an_unknown_row_none(): void
    {
        $viewer = Member::factory()->create();
        $expected = [
            'friend_requested' => [['requester_id' => 1], 'member'],
            'friend_request_accepted' => [['accepter_id' => 1], 'member'],
            'direct_message_received' => [['sender_id' => 1, 'direct_message_id' => 1], 'directMessage'],
            'diary_commented' => [['diary_id' => 1], 'diary'],
            'diary_posted' => [['diary_id' => 1], 'diary'],
            'group_topic_commented' => [['topic_id' => 1], 'topic'],
            'group_topic_posted' => [['topic_id' => 1], 'topic'],
            'group_event_commented' => [['event_id' => 1], 'event'],
            'group_event_posted' => [['event_id' => 1], 'event'],
            'group_event_arrangements_changed' => [['event_id' => 1], 'event'],
            'group_event_participation' => [['event_id' => 1], 'event'],
            'group_event_place_given' => [['event_id' => 1], 'event'],
            'group_joined' => [['group_id' => 1], 'group'],
            'group_join_requested' => [['group_id' => 1], 'group'],
            'group_admin_transfer_requested' => [['group_id' => 1], 'group'],
            'group_sub_admin_appointed' => [['group_id' => 1], 'group'],
            'group_join_approved' => [['group_id' => 1], 'group'],
            'group_todo_put_in_charge' => [['group_id' => 1, 'todo_id' => 1], 'todo'],
            'group_talk_mention' => [['message_id' => 1], 'talk'],
            'group_talk_new_message' => [['group_id' => 1], 'talk'],
            'timeline_mentioned' => [['post_id' => 1], 'timeline'],
            'timeline_posted' => [['post_id' => 1], 'timeline'],
            'timeline_replied' => [['post_id' => 1], 'timeline'],
            'from_a_plugin' => [['thing_id' => 1], null],
        ];
        $minutes = 0;
        foreach ($expected as $kind => [$data]) {
            $this->seedRow($viewer, $kind, $data, createdAt: now()->subMinutes(++$minutes));
        }

        $rows = $this->actingOnModern($viewer)->get('/notifications')->viewData('page')['props']['feed']['data'];

        $this->assertSame(array_map(fn (array $case): ?string => $case[1], $expected), array_column($rows, 'contentKind', 'kind'));
    }

    public function test_a_known_kind_without_its_id_names_no_kind(): void
    {
        $viewer = Member::factory()->create();
        $this->seedRow($viewer, 'diary_posted', ['author_id' => 1]);

        $this->actingOnModern($viewer)->get('/notifications')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('feed.data.0.contentKind', null));
    }

    public function test_two_pages_of_one_second_split_at_the_uuid_with_no_row_repeated_or_lost(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $at = now()->setTime(12, 0, 0);
        $ids = collect(range(1, 35))->map(fn () => $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()], createdAt: $at)->getKey());
        $expected = $ids->sortDesc()->values()->all();

        $head = $this->actingOnModern($viewer)->get('/notifications')->viewData('page');
        $cursor = $head['scrollProps']['feed']['nextPage'];
        $next = $this->actingOnModern($viewer)->get('/notifications?before='.urlencode($cursor))->viewData('page');

        $this->assertSame(array_slice($expected, 0, 30), array_column($head['props']['feed']['data'], 'id'));
        $this->assertSame(array_slice($expected, 30), array_column($next['props']['feed']['data'], 'id'));
        $this->assertSame($expected[29], explode('|', $cursor)[1]);
        $this->assertNull($next['scrollProps']['feed']['nextPage']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $head['props']['streamGeneration']);
        $this->assertNotSame($head['props']['streamGeneration'], $this->actingOnModern($viewer)->get('/notifications')->viewData('page')['props']['streamGeneration']);
        // A "load more" asks for the rows only, so the generation it holds stays and the list is not remounted mid-scroll.
        $partial = $this->actingOnModern($viewer)->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion(), 'X-Inertia-Partial-Component' => 'notifications/index', 'X-Inertia-Partial-Data' => 'feed'])->get('/notifications')->assertOk()->json('props');
        $this->assertArrayHasKey('feed', $partial);
        $this->assertArrayNotHasKey('streamGeneration', $partial);
        $this->actingOnModern($viewer)->get('/notifications?page=2')->assertRedirect('/notifications');
        // MySQL returns a same-second tie in id order even without the clause, so the SQL is pinned too.
        $orders = $this->orderClausesOn('notifications', fn () => $this->actingOnModern($viewer)->get('/notifications'));
        $this->assertContains('order by notifications.created_at desc, notifications.id desc', $orders);
    }

    public function test_feed_does_not_show_another_members_notifications(): void
    {
        [$viewer, $other, $actor] = Member::factory()->count(3)->create()->all();
        $this->seedRow($other, 'friend_requested', ['requester_id' => $actor->getKey()]);

        $this->actingOnModern($viewer)->get('/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('feed.data', 0));
    }

    public function test_withdrawn_actor_degrades_to_a_null_actor(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);
        $actor->delete();

        $this->actingOnModern($viewer)->get('/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('feed.data.0.actor', null)
                ->where('feed.data.0.label', __(':name sent you a %friend% request.', ['name' => __('%Withdrawn_member%')])),
            );
    }

    public function test_open_marks_the_row_read_and_redirects_to_its_target(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $message = DirectMessage::factory()->create(['sender_id' => $actor->getKey()]);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $viewer->getKey()]);
        $row = $this->seedRow($viewer, 'direct_message_received', ['sender_id' => $actor->getKey(), 'direct_message_id' => $message->getKey()]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect('/message/read/'.$message->getKey());

        $this->assertNotNull($row->fresh()->read_at);
    }

    public function test_open_falls_back_to_the_feed_when_the_message_left_the_inbox(): void
    {
        // No live inbox receipt (trashed/purged/never delivered) — the read page would 404, so
        // the row is marked read and the member lands back on the feed instead.
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'direct_message_received', ['sender_id' => $actor->getKey(), 'direct_message_id' => 34]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect(route('notifications.index'));

        $this->assertNotNull($row->fresh()->read_at);
    }

    public function test_open_redirects_a_friend_request_to_the_requests_page(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect('/friend/requests');
    }

    public function test_open_falls_back_to_the_feed_when_the_target_is_gone(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'friend_request_accepted', ['accepter_id' => $actor->getKey()]);
        $actor->delete();

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect(route('notifications.index'));

        $this->assertNotNull($row->fresh()->read_at);
    }

    public function test_open_redirects_a_diary_comment_to_the_diary(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $diary = Diary::factory()->create(['member_id' => $viewer->getKey()]);
        $row = $this->seedRow($viewer, 'diary_commented', ['commenter_id' => $actor->getKey(), 'diary_id' => $diary->getKey(), 'reason' => 'reply']);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect('/diary/'.$diary->getKey());
    }

    /** @return array<string, array{string}> */
    public static function threads(): array
    {
        return ['diary' => ['diary'], 'topic' => ['topic'], 'event' => ['event']];
    }

    /** The row of a comment, and the row of a reaction to it. */
    #[DataProvider('threads')]
    public function test_open_lands_on_the_comment_a_row_is_about(string $thread): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        [$parent, $comments, $path, $kind, $reactable] = match ($thread) {
            'diary' => [Diary::factory()->create(['member_id' => $viewer->getKey()]), DiaryComment::factory(), '/diary/', 'diary_commented', 'diaryComment'],
            'topic' => [GroupTopic::factory()->create(['member_id' => $viewer->getKey()]), GroupTopicComment::factory(), '/topics/', 'group_topic_commented', 'groupTopicComment'],
            'event' => [GroupEvent::factory()->create(['member_id' => $viewer->getKey()]), GroupEventComment::factory(), '/events/', 'group_event_commented', 'groupEventComment'],
        };
        $made = collect(range(1, 41))->map(fn (int $number) => $comments->create([$parent->getForeignKey() => $parent->getKey(), 'member_id' => $viewer->getKey(), 'number' => $number]));
        $open = function (int|array $commentId, bool $reaction) use ($viewer, $actor, $thread, $parent, $kind, $reactable) {
            $ids = ["{$thread}_id" => $parent->getKey(), 'comment_id' => $commentId];
            $row = $reaction
                ? $this->seedRow($viewer, ReactionReceivedNotification::KIND, ['reactable_type' => $reactable, 'reactable_id' => $commentId, ...$ids])
                : $this->seedRow($viewer, $kind, ['commenter_id' => $actor->getKey(), 'reason' => 'reply', ...$ids]);

            return $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open");
        };
        $url = $path.$parent->getKey();

        // Newest first, 20 a page: 41 to 22, 21 to 2, and 1.
        foreach (['' => [40, 21], '?page=2' => [20, 1], '?page=3' => [0]] as $page => $edges) {
            $ids = array_map(fn (int $index): int => $made[$index]->getKey(), $edges);
            foreach (['classic_default', 'modern_default'] as $surface) {
                config()->set('openpne.surface_mode', $surface);
                $shown = $this->actingAs($viewer)->get($url.$page)->assertOk();
                foreach ($ids as $id) {
                    $open($id, false)->assertRedirect("{$url}{$page}#comment-{$id}");
                    $open($id, true)->assertRedirect("{$url}{$page}#comment-{$id}");
                    $surface === 'classic_default'
                        ? $shown->assertSee('id="comment-'.$id.'"', false)
                        : $this->assertContains($id, array_column($shown->viewData('page')['props']['thread']['comments'], 'id'));
                }
            }
        }

        $made[0]->delete();
        foreach ([false, true] as $reaction) {
            // Gone, or no id at all.
            $open($made[0]->getKey(), $reaction)->assertRedirect($url);
            $open([$made[1]->getKey()], $reaction)->assertRedirect($url);
        }
    }

    public function test_open_redirects_a_diary_post_to_the_diary(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        $diary = Diary::factory()->create(['member_id' => $author->getKey()]);
        $row = $this->seedRow($viewer, 'diary_posted', ['author_id' => $author->getKey(), 'diary_id' => $diary->getKey()]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect('/diary/'.$diary->getKey());
    }

    public function test_open_falls_back_to_the_feed_when_the_diary_is_gone_or_hidden(): void
    {
        [$viewer, $actor, $owner] = Member::factory()->count(3)->create()->all();
        // A private diary the viewer once commented on but can no longer view.
        $hidden = Diary::factory()->private()->create(['member_id' => $owner->getKey()]);
        $gone = $this->seedRow($viewer, 'diary_commented', ['commenter_id' => $actor->getKey(), 'diary_id' => 424242, 'reason' => 'related']);
        $unviewable = $this->seedRow($viewer, 'diary_commented', ['commenter_id' => $actor->getKey(), 'diary_id' => $hidden->getKey(), 'reason' => 'related']);

        $this->actingAs($viewer)->post("/notifications/{$gone->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
        $this->actingAs($viewer)->post("/notifications/{$unviewable->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
    }

    public function test_open_redirects_a_mention_to_the_reply_in_its_thread(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        $root = TimelinePost::factory()->create(['member_id' => $author->getKey()]);
        $reply = TimelinePost::factory()->replyTo($root)->create(['member_id' => $author->getKey()]);
        $row = $this->seedRow($viewer, 'timeline_mentioned', ['author_id' => $author->getKey(), 'post_id' => $reply->getKey()]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect('/timeline/'.$root->getKey().'?reply='.$reply->getKey().'#timeline-'.$reply->getKey());
    }

    public function test_open_redirects_a_new_post_row_to_the_post(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey()]);
        $row = $this->seedRow($viewer, 'timeline_posted', ['author_id' => $author->getKey(), 'post_id' => $post->getKey()]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect('/timeline/'.$post->getKey());
    }

    public function test_open_redirects_a_reply_row_to_the_reply_in_its_thread(): void
    {
        [$viewer, $replier] = Member::factory()->count(2)->create()->all();
        $root = TimelinePost::factory()->create(['member_id' => $viewer->getKey()]);
        $reply = TimelinePost::factory()->replyTo($root)->create(['member_id' => $replier->getKey()]);
        $row = $this->seedRow($viewer, 'timeline_replied', [
            'replier_id' => $replier->getKey(), 'post_id' => $reply->getKey(), 'reason' => 'reply',
        ]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect('/timeline/'.$root->getKey().'?reply='.$reply->getKey().'#timeline-'.$reply->getKey());
    }

    public function test_a_reply_row_hydrates_the_replier_as_its_actor(): void
    {
        [$viewer, $replier] = Member::factory()->count(2)->create()->all();
        $root = TimelinePost::factory()->create(['member_id' => $viewer->getKey()]);
        $reply = TimelinePost::factory()->replyTo($root)->create(['member_id' => $replier->getKey()]);
        $this->seedRow($viewer, 'timeline_replied', [
            'replier_id' => $replier->getKey(), 'post_id' => $reply->getKey(), 'reason' => 'related',
        ]);

        $this->actingOnModern($viewer)->get('/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('feed.data.0.kind', 'timeline_replied')
                ->where('feed.data.0.reason', 'related')
                ->where('feed.data.0.actor.name', $replier->name)
                ->where('feed.data.0.label', __(':name commented on a %activity% post you commented on.', ['name' => $replier->name])),
            );
    }

    public function test_open_falls_back_to_the_feed_when_a_broadcast_row_is_no_longer_viewable(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        $hidden = TimelinePost::factory()->private()->create(['member_id' => $author->getKey()]);
        $row = $this->seedRow($viewer, 'timeline_posted', ['author_id' => $author->getKey(), 'post_id' => $hidden->getKey()]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
    }

    public function test_open_falls_back_to_the_feed_when_the_mentioning_post_is_gone_or_hidden(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        $hidden = TimelinePost::factory()->private()->create(['member_id' => $author->getKey()]);
        $gone = $this->seedRow($viewer, 'timeline_mentioned', ['author_id' => $author->getKey(), 'post_id' => 424242]);
        $unviewable = $this->seedRow($viewer, 'timeline_mentioned', ['author_id' => $author->getKey(), 'post_id' => $hidden->getKey()]);

        $this->actingAs($viewer)->post("/notifications/{$gone->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
        $this->actingAs($viewer)->post("/notifications/{$unviewable->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
    }

    public function test_open_redirects_a_topic_comment_to_the_topic(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $topic = GroupTopic::factory()->create(['member_id' => $viewer->getKey()]);
        $row = $this->seedRow($viewer, 'group_topic_commented', ['commenter_id' => $actor->getKey(), 'topic_id' => $topic->getKey(), 'reason' => 'reply']);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect('/topics/'.$topic->getKey());
    }

    public function test_open_redirects_a_new_topic_and_event_to_their_pages(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        $topic = GroupTopic::factory()->create(['member_id' => $author->getKey()]);
        $event = GroupEvent::factory()->create(['member_id' => $author->getKey()]);
        $topicRow = $this->seedRow($viewer, 'group_topic_posted', ['author_id' => $author->getKey(), 'topic_id' => $topic->getKey()]);
        $eventRow = $this->seedRow($viewer, 'group_event_posted', ['author_id' => $author->getKey(), 'event_id' => $event->getKey()]);

        $this->actingAs($viewer)->post("/notifications/{$topicRow->getKey()}/open")
            ->assertRedirect('/topics/'.$topic->getKey());
        $this->actingAs($viewer)->post("/notifications/{$eventRow->getKey()}/open")
            ->assertRedirect('/events/'.$event->getKey());
    }

    public function test_open_falls_back_to_the_feed_when_the_board_is_gone_or_unreadable(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        // A members-only board the viewer is not a member of: the topic exists but is unreadable.
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $hidden = GroupTopic::factory()->create(['group_id' => $group->getKey()]);
        $gone = $this->seedRow($viewer, 'group_event_commented', ['commenter_id' => $actor->getKey(), 'event_id' => 424242, 'reason' => 'reply']);
        $unreadable = $this->seedRow($viewer, 'group_topic_commented', ['commenter_id' => $actor->getKey(), 'topic_id' => $hidden->getKey(), 'reason' => 'related']);

        $this->actingAs($viewer)->post("/notifications/{$gone->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
        $this->actingAs($viewer)->post("/notifications/{$unreadable->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
    }

    public function test_open_redirects_a_community_join_to_the_community(): void
    {
        [$viewer, $joiner] = Member::factory()->count(2)->create()->all();
        $group = Group::factory()->create();
        $row = $this->seedRow($viewer, 'group_joined', ['new_member_id' => $joiner->getKey(), 'group_id' => $group->getKey()]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect('/groups/'.$group->getKey());
    }

    public function test_open_falls_back_to_the_feed_when_the_community_is_gone(): void
    {
        [$viewer, $joiner] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'group_joined', ['new_member_id' => $joiner->getKey(), 'group_id' => 424242]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
    }

    public function test_a_join_request_hydrates_the_requester_and_opens_the_pending_page_for_an_admin_only(): void
    {
        [$admin, $formerAdmin, $requester] = Member::factory()->count(3)->create()->all();
        $group = Group::factory()->create();
        $group->members()->create(['member_id' => $admin->getKey(), 'role' => GroupRole::Admin]);
        $group->members()->create(['member_id' => $formerAdmin->getKey(), 'role' => GroupRole::Member]);
        $data = ['requester_id' => $requester->getKey(), 'group_id' => $group->getKey()];
        $row = $this->seedRow($admin, 'group_join_requested', $data);
        $stale = $this->seedRow($formerAdmin, 'group_join_requested', $data);
        $dissolved = $this->seedRow($admin, 'group_join_requested', ['requester_id' => $requester->getKey(), 'group_id' => 424242]);

        $this->actingOnModern($admin)->get('/notifications')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('feed.data.0.actor.name', $requester->name));

        $this->actingAs($admin)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect('/groups/'.$group->getKey().'/members/pending');
        $this->actingAs($formerAdmin)->post("/notifications/{$stale->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
        $this->actingAs($admin)->post("/notifications/{$dissolved->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
    }

    public function test_admin_transfer_and_sub_admin_kinds_hydrate_their_actor_and_link_to_the_community(): void
    {
        [$viewer, $requester, $appointer] = Member::factory()->count(3)->create()->all();
        $group = Group::factory()->create();
        $appointed = $this->seedRow($viewer, 'group_sub_admin_appointed', ['appointer_id' => $appointer->getKey(), 'group_id' => $group->getKey()], createdAt: now()->subMinute());
        $transfer = $this->seedRow($viewer, 'group_admin_transfer_requested', ['requester_id' => $requester->getKey(), 'group_id' => $group->getKey()], createdAt: now());

        $this->actingOnModern($viewer)->get('/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('feed.data.0.kind', 'group_admin_transfer_requested')
                ->where('feed.data.0.actor.name', $requester->name)
                ->where('feed.data.1.kind', 'group_sub_admin_appointed')
                ->where('feed.data.1.actor.name', $appointer->name),
            );

        $this->actingAs($viewer)->post("/notifications/{$transfer->getKey()}/open")
            ->assertRedirect('/groups/'.$group->getKey());
        $this->actingAs($viewer)->post("/notifications/{$appointed->getKey()}/open")
            ->assertRedirect('/groups/'.$group->getKey());
    }

    public function test_admin_transfer_falls_back_to_the_feed_when_the_community_is_gone(): void
    {
        [$viewer, $requester] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'group_admin_transfer_requested', ['requester_id' => $requester->getKey(), 'group_id' => 424242]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
    }

    /** Answers exactly as a row that is no longer there does, so it says nothing about whether the id exists. */
    public function test_open_rejects_another_members_notification(): void
    {
        [$viewer, $other, $actor] = Member::factory()->count(3)->create()->all();
        $row = $this->seedRow($other, 'friend_requested', ['requester_id' => $actor->getKey()]);

        $this->actingAs($viewer)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect(route('notifications.index'));

        $this->assertNull($row->fresh()->read_at);
    }

    /** A row replaced between the feed rendering and the tap (the talk broadcast does that). */
    public function test_open_returns_to_the_feed_when_the_row_is_gone(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);
        $id = $row->getKey();
        $row->delete();

        $this->actingAs($viewer)->post("/notifications/{$id}/open")
            ->assertRedirect(route('notifications.index'));
    }

    public function test_read_all_marks_only_own_unread_rows(): void
    {
        [$viewer, $other, $actor] = Member::factory()->count(3)->create()->all();
        $mine = $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);
        $theirs = $this->seedRow($other, 'friend_requested', ['requester_id' => $actor->getKey()]);

        $this->actingAs($viewer)->from('/notifications')->post('/notifications/read-all')
            ->assertRedirect('/notifications');

        $this->assertNotNull($mine->fresh()->read_at);
        $this->assertNull($theirs->fresh()->read_at);
    }

    public function test_read_all_returns_to_the_page_it_was_on_or_to_the_list(): void
    {
        $this->actingAs(Member::factory()->create());

        $this->from(url('/notifications?before=42'))->post('/notifications/read-all')->assertRedirect('/notifications?before=42');
        $this->from('https://elsewhere.example/page')->post('/notifications/read-all')->assertRedirect('/notifications');
    }

    public function test_unread_shared_prop_counts_unread_feed_rows(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);
        $this->seedRow($viewer, 'direct_message_received', ['sender_id' => $actor->getKey(), 'direct_message_id' => 1], readAt: now());

        $this->actingAs($viewer)->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('unread.notifications', 1));
    }

    public function test_marking_feed_read_does_not_consume_the_layer1_friend_request_badge(): void
    {
        [$viewer, $requester] = Member::factory()->count(2)->create()->all();
        DB::table('friend_requests')->insert(['requester_id' => $requester->getKey(), 'target_id' => $viewer->getKey(), 'created_at' => now()]);
        $this->seedRow($viewer, 'friend_requested', ['requester_id' => $requester->getKey()]);

        $this->actingAs($viewer)->post('/notifications/read-all');

        $this->actingAs($viewer)->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('unread.friendRequests', 1)
                ->where('unread.notifications', 0),
            );
    }

    public function test_the_partial_reload_a_restored_feed_sends_answers_with_fresh_read_state(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()]);

        $this->actingOnModern($viewer)->get('/notifications')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('feed.data.0.read', false)
                ->where('unread.notifications', 1),
            );

        $row->markAsRead(); // what opening the row did, one navigation ago
        $this->freshRequestState();

        $this->actingOnModern($viewer)
            ->withHeaders([
                'X-Inertia' => 'true',
                'X-Inertia-Version' => (string) Inertia::getVersion(),
                'X-Inertia-Partial-Component' => 'notifications/index',
                'X-Inertia-Partial-Data' => 'feed,unread',
            ])
            ->get('/notifications')
            ->assertOk()
            // A partial reload answers as JSON, so this reads the page object rather than the view's.
            ->assertJsonPath('props.feed.data.0.read', true)
            ->assertJsonPath('props.unread.notifications', 0);
    }

    /**
     * The suite runs classic_default, so a test about the Modern payload has to ask for that surface — the
     * same feed on Classic answers with Blade.
     */
    private function actingOnModern(Member $viewer): static
    {
        config()->set('openpne.surface_mode', 'modern_default');

        return $this->actingAs($viewer);
    }

    /** @param array<string, mixed> $data */
    private function seedRow(Member $member, string $kind, array $data, ?\DateTimeInterface $createdAt = null, ?\DateTimeInterface $readAt = null): DatabaseNotification
    {
        /** @var DatabaseNotification $row */
        $row = $member->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => $kind === 'direct_message_received' ? DirectMessageReceivedNotification::class : FriendRequestedNotification::class,
            'data' => ['kind' => $kind, ...$data],
            'read_at' => $readAt,
            'created_at' => $createdAt ?? now(),
        ]);

        return $row;
    }

    public function test_a_page_reached_by_cursor_names_the_head_and_the_head_names_nothing(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create()->all();
        $row = $this->seedRow($viewer, 'friend_requested', ['requester_id' => $actor->getKey()], createdAt: now()->subHour());
        $cursor = (string) StreamCursor::of($row);
        $row->delete();

        $this->actingOnModern($viewer)->get('/notifications')->assertInertia(fn (AssertableInertia $page) => $page->where('headUrl', null));
        $this->actingOnModern($viewer)->get('/notifications?before='.urlencode($cursor))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('feed.data', 0)
            ->where('headUrl', route('notifications.index')));
    }
}
