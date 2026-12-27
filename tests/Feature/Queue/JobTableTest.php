<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Features\GroupTalk\GroupTalkNotifyMode;
use App\Jobs\BroadcastGroupMessagePosted;
use App\Jobs\BroadcastTimelinePosted;
use App\Jobs\BroadcastTopicPosted;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\Friend\FriendRequestedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Queue\JobTable;
use App\Support\SnsSettingKey;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\FakesWebPushTransport;
use Tests\TestCase;

/** A broadcast's jobs share a commit where they are rows of a table (docs/internals/notifications.md, "Broadcast fan-out"). */
class JobTableTest extends TestCase
{
    use FakesWebPushTransport;
    use RefreshDatabase;

    public function test_a_broadcasts_jobs_are_committed_together_on_the_database_queue(): void
    {
        config(['queue.default' => 'database']);
        $post = $this->newPost();
        $outside = DB::transactionLevel();
        $levels = [];
        Event::listen(function (JobQueued $event) use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });
        $begun = 0;
        Event::listen(function (TransactionBeginning $event) use (&$begun): void {
            $begun++;
        });

        $this->broadcast($post);

        // A mail for each of the three others; their rows are written already.
        $this->assertSame(array_fill(0, 3, $outside + 1), $levels);
        $this->assertSame(1, $begun);
        $this->assertSame(3, DB::table('jobs')->count());
        $this->assertSame(3, DB::table('notifications')->count());
    }

    /** @return list<array{string}> */
    public static function queuesWithoutATable(): array
    {
        return [['sync'], ['deferred']];
    }

    #[DataProvider('queuesWithoutATable')]
    public function test_no_transaction_is_held_while_a_queue_without_a_table_sends(string $queue): void
    {
        config(['queue.default' => $queue]);
        $post = $this->newPost();
        $outside = DB::transactionLevel();
        $levels = [];
        Event::listen(function (NotificationSending $event) use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $this->broadcast($post);
        app(DeferredCallbackCollection::class)->invoke();

        $this->assertSame(array_fill(0, 3, $outside), $levels);
    }

    public function test_the_pushes_of_a_broadcast_are_committed_together_too(): void
    {
        $this->configureVapid();
        $post = $this->newPost();
        foreach (Member::query()->get() as $member) {
            $member->setNotificationSetting(NotificationKind::TimelineNewPost, NotificationChannel::Mail, false);
            $member->updatePushSubscription("https://push.example/{$member->getKey()}", str_repeat('p', 87), str_repeat('a', 22), 'aes128gcm');
        }
        config(['queue.default' => 'database']);
        $outside = DB::transactionLevel();
        $levels = [];
        Event::listen(function (JobQueued $event) use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $this->broadcast($post);

        $this->assertSame([$outside + 1], array_values(array_unique($levels)));
    }

    public function test_a_group_topics_broadcast_is_committed_together_too(): void
    {
        $group = Group::factory()->create();
        $members = Member::factory()->count(3)->create();
        foreach ($members as $member) {
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        }
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $members[0]->getKey()]);
        config(['queue.default' => 'database']);
        $outside = DB::transactionLevel();
        $levels = [];
        Event::listen(function (JobQueued $event) use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $this->app->call([new BroadcastTopicPosted((int) $topic->getKey()), 'handle']);

        $this->assertNotEmpty($levels);
        $this->assertSame([$outside + 1], array_values(array_unique($levels)));
    }

    public function test_a_failure_part_way_leaves_none_of_its_rows(): void
    {
        config(['queue.default' => 'database']);
        $member = Member::factory()->create();

        try {
            JobTable::commitTogether(function () use ($member): void {
                $member->notify(new FriendRequestedNotification($member));
                throw new RuntimeException('Lost.');
            });
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $e) {
            $this->assertSame('Lost.', $e->getMessage());
        }

        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_talk_message_told_to_the_whole_group_is_committed_together_too(): void
    {
        $this->setSnsSetting(SnsSettingKey::GroupTalkNotifyDefault, GroupTalkNotifyMode::All->value);
        $group = Group::factory()->create();
        $members = Member::factory()->count(3)->create();
        foreach ($members as $member) {
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        }
        $members[1]->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Mail, true);
        $message = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $members[0]->getKey()]);
        config(['queue.default' => 'database']);
        $outside = DB::transactionLevel();
        $levels = [];
        Event::listen(function (JobQueued $event) use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $this->app->call([new BroadcastGroupMessagePosted((int) $message->getKey()), 'handle']);

        $this->assertNotEmpty($levels);
        $this->assertSame([$outside + 1], array_values(array_unique($levels)));
    }

    public function test_a_chunk_whose_connection_is_lost_is_queued_once_more_and_stored_once(): void
    {
        config(['queue.default' => 'database']);
        [$member, $requester] = Member::factory()->count(2)->create()->all();
        $runs = 0;

        JobTable::commitTogether(function () use ($member, $requester, &$runs): void {
            $member->notify(new FriendRequestedNotification($requester));
            if (++$runs === 1) {
                throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        });

        $this->assertSame(2, $runs);
        // A mail and a row, of the second run alone.
        $this->assertSame(2, DB::table('jobs')->count());
    }

    public function test_a_connection_that_stays_lost_fails_the_broadcast(): void
    {
        config(['queue.default' => 'database']);
        $runs = 0;

        $this->expectException(PDOException::class);

        try {
            JobTable::commitTogether(function () use (&$runs): void {
                $runs++;
                throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            });
        } finally {
            $this->assertSame(2, $runs);
        }
    }

    /** The channels are decided before a job is stored, so its payload does not ask for the settings back. */
    public function test_a_queued_notification_does_not_read_the_members_settings_again(): void
    {
        [$member, $requester] = Member::factory()->count(2)->create()->all();
        DB::table('friend_requests')->insert(['requester_id' => $requester->getKey(), 'target_id' => $member->getKey(), 'created_at' => now()]);

        $reads = array_filter(
            $this->applicationQueryCounts(fn () => $member->fresh()->notify(new FriendRequestedNotification($requester))),
            fn (string $sql): bool => str_contains($sql, 'member_notification_settings'),
            ARRAY_FILTER_USE_KEY,
        );

        $this->assertSame(1, array_sum($reads));
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $member->getKey())->count());
    }

    private function newPost(): TimelinePost
    {
        [$author] = Member::factory()->count(4)->create()->all();

        return TimelinePost::factory()->create(['member_id' => $author->getKey()]);
    }

    private function broadcast(TimelinePost $post): void
    {
        app()->call([new BroadcastTimelinePosted((int) $post->getKey()), 'handle']);
    }
}
