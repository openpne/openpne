<?php

namespace Tests\Feature\Home;

use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DiaryImage;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\LinkCard;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Models\TimelinePostImage;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_dashboard_renders_the_four_digests(): void
    {
        $viewer = Member::factory()->create();
        TimelinePost::factory()->create(['member_id' => $viewer->getKey(), 'visibility' => Visibility::Members]);
        Diary::factory()->create(['visibility' => Visibility::Members]);           // all-members feed
        Diary::factory()->create(['member_id' => $viewer->getKey(), 'visibility' => Visibility::Private]); // own
        $group = Group::factory()->create();
        GroupMember::factory()->member()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey()]);

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->component('dashboard')
                ->has('diaries')
                ->has('timeline', 1)
                ->has('groupActivity', 1)
                ->where('groupActivity.0.kind', 'topic')
                ->where('groupActivity.0.id', $topic->getKey())
                ->where('groupActivity.0.participantCount', null) // topics have no roster
                ->where('groupActivity.0.group.imageUrl', null) // no community image in this fixture
                ->has('myDiaries', 1)
                ->missing('groups')
            );
    }

    public function test_dashboard_timeline_digest_carries_reply_counts(): void
    {
        $viewer = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $viewer->getKey(), 'visibility' => Visibility::Members]);
        TimelinePost::factory()->count(2)->create([
            'member_id' => $viewer->getKey(),
            'in_reply_to_id' => $post->getKey(),
            'visibility' => Visibility::Members,
        ]);

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('timeline.0.id', $post->getKey())
                ->where('timeline.0.replyCount', 2)
            );
    }

    /** The row draws the words alone, so what hangs on a post is neither read nor sent. */
    public function test_dashboard_timeline_digest_reads_only_what_its_row_draws(): void
    {
        $viewer = Member::factory()->create();
        $post = TimelinePost::factory()->create([
            'visibility' => Visibility::Members,
            'body' => 'See https://example.com/a',
            'link_card_id' => LinkCard::factory()->create(['url' => 'https://example.com/a'])->getKey(),
        ]);
        TimelinePostImage::factory()->create(['timeline_post_id' => $post->getKey()]);
        CreatePoll::in($post, new PollDraft('Which day?', ['Sat', 'Sun']));

        $queries = $this->applicationQueryCounts(fn () => $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('timeline.0.author.id', $post->member_id)
                ->where('timeline.0', fn ($row): bool => $row->keys()->all() === ['id', 'body', 'replyCount', 'author', 'createdAt'])
            ));

        $this->assertSame([], preg_grep('/from ["`](timeline_post_\w+|link_cards|polls|poll_\w+)["`]/', array_keys($queries)));
    }

    public function test_dashboard_community_activity_carries_event_participant_counts(): void
    {
        $viewer = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->member()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey()]);
        $event->participants()->attach([$viewer->getKey(), Member::factory()->create()->getKey()]);

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('groupActivity.0.kind', 'event')
                ->where('groupActivity.0.id', $event->getKey())
                ->where('groupActivity.0.participantCount', 2)
            );
    }

    public function test_community_activity_carries_the_community_image(): void
    {
        $viewer = Member::factory()->create();
        $group = Group::factory()->create(['file_id' => File::factory()->create()->getKey()]);
        GroupMember::factory()->member()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        GroupTopic::factory()->create(['group_id' => $group->getKey()]);

        $expected = $group->image->thumbnailUrl(120, 120, square: true);

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('groupActivity.0.group.imageUrl', $expected));

        $this->actingAs($viewer)
            ->get('/groups/recent')
            ->assertInertia(fn ($page) => $page->where('activity.0.group.imageUrl', $expected));
    }

    public function test_community_recent_carries_event_participant_counts(): void
    {
        $viewer = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->member()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey()]);
        $event->participants()->attach([$viewer->getKey(), Member::factory()->create()->getKey()]);

        $this->actingAs($viewer)
            ->get('/groups/recent')
            ->assertInertia(fn ($page) => $page
                ->component('community/recent')
                ->where('activity.0.kind', 'event')
                ->where('activity.0.participantCount', 2)
            );
    }

    public function test_the_dashboard_carries_no_talk_digest(): void
    {
        $viewer = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->member()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => Member::factory()->create()->getKey()]);

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->missing('talkRooms'));
    }

    public function test_the_friend_digest_holds_what_friends_let_friends_read(): void
    {
        $viewer = Member::factory()->create();
        $friend = Member::factory()->create();
        $blockingFriend = Member::factory()->create();
        $this->makeFriends($viewer, $friend);
        $this->makeFriends($viewer, $blockingFriend);
        DB::table('member_blocks')->insert(['blocker_id' => $blockingFriend->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);

        $forFriends = Diary::factory()->create(['member_id' => $friend->getKey(), 'visibility' => Visibility::Friends]);
        Diary::factory()->create(['member_id' => $friend->getKey(), 'visibility' => Visibility::Private]);
        Diary::factory()->create(['member_id' => $blockingFriend->getKey(), 'visibility' => Visibility::Members]);
        Diary::factory()->create(['visibility' => Visibility::Members]); // a stranger's

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->has('friendDiaries', 1)
                ->where('friendDiaries.0.id', $forFriends->getKey())
            );
    }

    public function test_the_comment_history_digest_leads_with_the_last_commented_diary(): void
    {
        $viewer = Member::factory()->create();
        $first = Diary::factory()->create(['visibility' => Visibility::Members, 'created_at' => now()->subWeek()]);
        $second = Diary::factory()->create(['visibility' => Visibility::Members]);
        DiaryComment::factory()->create(['diary_id' => $second->getKey(), 'member_id' => $viewer->getKey(), 'created_at' => now()->subDay()]);
        $last = DiaryComment::factory()->create(['diary_id' => $first->getKey(), 'member_id' => $viewer->getKey(), 'created_at' => now()]);

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->has('commentedDiaries', 2)
                ->where('commentedDiaries.0.id', $first->getKey())
                ->where('commentedDiaries.0.createdAt', $last->created_at->toIso8601String())
            );
    }

    public function test_the_friend_digest_goes_with_the_friend_unit(): void
    {
        $viewer = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($viewer, $friend);
        Diary::factory()->create(['member_id' => $friend->getKey(), 'visibility' => Visibility::Members]);

        $this->setSnsSetting(SnsSettingKey::FeatureFriendEnabled, false);
        $this->freshRequestState();

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('friendDiaries', [])->has('diaries', 1));
    }

    public function test_a_pending_admin_nomination_is_a_notice(): void
    {
        $viewer = Member::factory()->create();
        $group = Group::factory()->create();
        $group->forceFill(['pending_admin_member_id' => $viewer->getKey()])->save();
        Group::factory()->create()->forceFill(['pending_admin_member_id' => Member::factory()->create()->getKey()])->save();

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->has('announcements.adminTransfers', 1)
                ->where('announcements.adminTransfers.0', ['groupId' => $group->getKey(), 'groupName' => $group->name])
            );

        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $this->freshRequestState();

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('announcements.adminTransfers', []));
    }

    /** @return array<string, array{bool, bool, bool}> */
    public static function ties(): array
    {
        return [
            'neither a friend nor a group' => [false, false, true],
            'a friend' => [true, false, false],
            'a group' => [false, true, false],
            'both' => [true, true, false],
        ];
    }

    #[DataProvider('ties')]
    public function test_a_member_with_no_friend_and_no_group_is_a_newcomer(bool $hasFriend, bool $hasGroup, bool $newcomer): void
    {
        $viewer = Member::factory()->create();
        if ($hasFriend) {
            $this->makeFriends($viewer, Member::factory()->create());
        }
        if ($hasGroup) {
            GroupMember::factory()->member()->create(['group_id' => Group::factory()->create()->getKey(), 'member_id' => $viewer->getKey()]);
        }
        // A feed with rows does not decide it: a long-standing member of a quiet site is no newcomer.
        Diary::factory()->create(['visibility' => Visibility::Members]);

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('newcomer', $newcomer));
    }

    public function test_a_switched_off_unit_counts_as_nothing_joined(): void
    {
        $viewer = Member::factory()->create();
        $this->makeFriends($viewer, Member::factory()->create());

        $this->setSnsSetting(SnsSettingKey::FeatureFriendEnabled, false);
        $this->freshRequestState();
        $this->actingAs($viewer)->get('/dashboard')->assertInertia(fn ($page) => $page->where('newcomer', true));

        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $this->freshRequestState();
        $this->actingAs($viewer)->get('/dashboard')->assertInertia(fn ($page) => $page->where('newcomer', false));

        $joined = Member::factory()->create();
        GroupMember::factory()->member()->create(['group_id' => Group::factory()->create()->getKey(), 'member_id' => $joined->getKey()]);
        $this->setSnsSetting(SnsSettingKey::FeatureFriendEnabled, true);
        $this->freshRequestState();
        $this->actingAs($joined)->get('/dashboard')->assertInertia(fn ($page) => $page->where('newcomer', true));
    }

    private function makeFriends(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }

    public function test_each_digest_is_capped_to_the_preview_size(): void
    {
        $viewer = Member::factory()->create();
        Diary::factory()->count(6)->create(['visibility' => Visibility::Members]);

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->component('dashboard')->has('diaries', 5));
    }

    public function test_carries_author_avatars_without_an_n_plus_1(): void
    {
        $viewer = Member::factory()->create();
        // Several diaries and timeline posts, each by a distinct author, so a lazy avatar load would
        // scale with the row count.
        foreach (Member::factory()->count(4)->create() as $author) {
            Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
            TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Open]);
        }

        // The viewer's own diaries, each with an image: the my-diaries digest reads a per-row
        // images_count, so a missing withCount('images') would lazy-load one query per diary.
        foreach (Diary::factory()->count(4)->create(['member_id' => $viewer->getKey(), 'visibility' => Visibility::Private]) as $diary) {
            DiaryImage::factory()->create(['diary_id' => $diary->getKey()]);
        }

        // Four joined groups with an image and a rostered event each, plus a fifth with a topic: a
        // dropped community.image eager load then costs four queries rather than hiding as +1.
        foreach (range(1, 4) as $ignored) {
            $group = Group::factory()->create(['file_id' => File::factory()->create()->getKey()]);
            GroupMember::factory()->member()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
            $event = GroupEvent::factory()->create(['group_id' => $group->getKey()]);
            $event->participants()->attach(Member::factory()->create()->getKey());
        }
        $topicGroup = Group::factory()->create(['file_id' => File::factory()->create()->getKey()]);
        GroupMember::factory()->member()->create(['group_id' => $topicGroup->getKey(), 'member_id' => $viewer->getKey()]);
        GroupTopic::factory()->create(['group_id' => $topicGroup->getKey()]);

        // Four friends with a diary and an image each: the friend digest reads the same per-row
        // avatar and counts as the all-members one.
        foreach (Member::factory()->count(4)->create() as $friend) {
            $this->makeFriends($viewer, $friend);
            $diary = Diary::factory()->create(['member_id' => $friend->getKey(), 'visibility' => Visibility::Friends]);
            DiaryImage::factory()->create(['diary_id' => $diary->getKey()]);
        }

        // Four diaries the viewer commented on, each by a distinct author and with an image.
        foreach (Member::factory()->count(4)->create() as $author) {
            $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
            DiaryImage::factory()->create(['diary_id' => $diary->getKey()]);
            DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'member_id' => $viewer->getKey()]);
        }

        // Outside the count: the first request writes last_login_at and fills the caches.
        $this->actingAs($viewer)->get('/dashboard')->assertOk();
        $queries = $this->countApplicationQueries(fn () => $this->get('/dashboard')->assertOk());

        // Bounded by the feeds and their eager loads, never by the row count (steady state 33).
        $this->assertLessThan(37, $queries, "dashboard ran {$queries} queries — a per-row avatar/count/image is likely lazy-loading");
    }

    public function test_announcements_are_zeroed_when_nothing_needs_attention(): void
    {
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('announcements.friendRequests', 0)
                ->where('announcements.unreadMessages', 0)
                ->where('announcements.groupApprovals', [])
            );
    }

    public function test_announcements_report_pending_requests_unread_and_approvals(): void
    {
        $viewer = Member::factory()->create();
        $requester = Member::factory()->create();
        DB::table('friend_requests')->insert(['requester_id' => $requester->getKey(), 'target_id' => $viewer->getKey(), 'created_at' => now()]);

        $message = DirectMessage::factory()->create(['sender_id' => $requester->getKey()]);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $viewer->getKey()]);

        $group = Group::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $group->applicants()->attach(Member::factory()->create()->getKey());

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('announcements.friendRequests', 1)
                ->where('announcements.unreadMessages', 1)
                ->has('announcements.groupApprovals', 1)
                ->where('announcements.groupApprovals.0.groupId', $group->getKey())
                ->where('announcements.groupApprovals.0.count', 1)
            );
    }

    private function pollIn(Model $post, string $question, mixed ...$draft): Poll
    {
        CreatePoll::in($post, new PollDraft(...['question' => $question, 'options' => ['Sat', 'Sun'], 'closesAt' => CarbonImmutable::now()->addDay(), ...$draft]));

        return Poll::query()->with('options')->where('question', $question)->sole();
    }

    /** @return array{polls: list<array<string, mixed>>, morePolls: int} */
    private function awaiting(Member $viewer): array
    {
        $announcements = [];
        $this->actingAs($viewer)->get('/dashboard')->assertInertia(function ($page) use (&$announcements): void {
            $announcements = $page->toArray()['props']['announcements'];
        });

        return ['polls' => $announcements['polls'], 'morePolls' => $announcements['morePolls']];
    }

    public function test_polls_of_the_viewers_groups_wait_for_their_answer_by_deadline(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeaturePollsEnabled, true);
        $viewer = Member::factory()->create();
        $other = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'Walkers']);
        foreach ([$viewer, $other] as $member) {
            GroupMember::factory()->member()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        }
        $topic = fn (Member $by, ?Group $in = null): GroupTopic => GroupTopic::factory()->create(['group_id' => ($in ?? $group)->getKey(), 'member_id' => $by->getKey()]);
        $now = CarbonImmutable::now();

        $later = $this->pollIn($topic($other), 'Later', closesAt: $now->addDays(3));
        $talk = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $other->getKey()]);
        $sooner = $this->pollIn($talk, 'Sooner', closesAt: $now->addHour());
        $comment = GroupTopicComment::factory()->create(['group_topic_id' => $topic($other)->getKey(), 'member_id' => $other->getKey()]);
        $between = $this->pollIn($comment, 'Between', closesAt: $now->addDays(2));

        $this->pollIn($topic($other), 'No deadline', closesAt: null);
        $this->pollIn($topic($viewer), 'My own');
        $this->pollIn($topic($other, Group::factory()->create()), 'A group I am not in');
        $this->pollIn(Diary::factory()->create(['visibility' => Visibility::Members]), 'In a diary');
        $this->pollIn($topic($other), 'Closed by hand')->forceFill(['closed_at' => $now])->save();
        $this->pollIn($topic($other), 'Over')->forceFill(['closes_at' => $now->subMinute()])->save();
        $voted = $this->pollIn($topic($other), 'Voted');
        DB::table('poll_votes')->insert(['poll_id' => $voted->getKey(), 'poll_option_id' => $voted->options[0]->getKey(), 'member_id' => $viewer->getKey(), 'created_at' => $now]);

        ['polls' => $polls, 'morePolls' => $more] = $this->awaiting($viewer);

        $this->assertSame([$sooner->getKey(), $between->getKey(), $later->getKey()], array_column($polls, 'id'));
        $this->assertSame(0, $more);
        $this->assertSame('Walkers', $polls[0]['groupName']);
        $this->assertStringContainsString("m={$talk->getKey()}", $polls[0]['url']);
        $this->assertStringEndsWith("#poll-{$between->getKey()}", $polls[1]['url']);

        $this->setSnsSetting(SnsSettingKey::FeaturePollsEnabled, false);
        $this->assertSame(['polls' => [], 'morePolls' => 0], $this->awaiting($viewer));
    }

    public function test_a_poll_the_viewer_will_not_answer_is_put_away_and_still_takes_their_vote(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeaturePollsEnabled, true);
        [$viewer, $other] = Member::factory()->count(2)->create();
        $group = Group::factory()->create();
        foreach ([$viewer, $other] as $member) {
            GroupMember::factory()->member()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        }
        $poll = $this->pollIn(GroupTopic::factory()->create(['group_id' => $group->getKey()]), 'Which day?', closesAt: CarbonImmutable::now()->addDay());
        $foreign = $this->pollIn(GroupTopic::factory()->create(['group_id' => Group::factory()->create()->getKey()]), 'Not mine', closesAt: CarbonImmutable::now()->addDay());

        foreach ([1, 2] as $_) {
            $this->actingAs($viewer)->from('/dashboard')->post("/polls/{$poll->getKey()}/pass")->assertRedirect('/dashboard')->assertSessionHas('status');
        }
        $this->post("/polls/{$foreign->getKey()}/pass")->assertNotFound();

        $this->assertDatabaseCount('poll_passes', 1);
        $this->assertSame([], $this->awaiting($viewer)['polls']);
        $this->assertCount(1, $this->awaiting($other)['polls']);
        $this->actingAs($viewer)->post("/polls/{$poll->getKey()}/vote", ['option' => $poll->options[0]->getKey(), 'chosen' => true])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('poll_votes', ['poll_id' => $poll->getKey(), 'member_id' => $viewer->getKey()]);

        $this->travel(2)->days();
        $this->post("/polls/{$poll->getKey()}/pass")->assertSessionHas('status', __('This poll has ended.'));
    }

    public function test_only_the_first_polls_to_end_are_listed_and_the_rest_counted(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeaturePollsEnabled, true);
        $viewer = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->member()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        foreach (range(1, 7) as $n) {
            $this->pollIn(GroupTopic::factory()->create(['group_id' => $group->getKey()]), "Poll {$n}", closesAt: CarbonImmutable::now()->addHours($n));
        }

        ['polls' => $polls, 'morePolls' => $more] = $this->awaiting($viewer);

        $this->assertSame(['Poll 1', 'Poll 2', 'Poll 3', 'Poll 4', 'Poll 5'], array_column($polls, 'question'));
        $this->assertSame(2, $more);
    }

    public function test_dashboard_renders_inertia_under_modern_only(): void
    {
        config()->set('openpne.surface_mode', 'modern_only');
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->component('dashboard')
                ->has('diaries')
                ->has('timeline')
                ->has('groupActivity')
                ->has('myDiaries')
            );
    }
}
