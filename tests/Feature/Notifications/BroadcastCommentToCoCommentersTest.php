<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Features\GroupTopic\Actions\CreateTopicComment;
use App\Features\GroupTopic\TopicReadAccess;
use App\Jobs\BroadcastCommentToCoCommenters;
use App\Jobs\BroadcastTopicCommentPosted;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Notifications\CommentReason;
use App\Notifications\GroupTopic\TopicCommentBroadcastNotification;
use App\Notifications\GroupTopic\TopicCommentedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ReadsBroadcasts;
use Tests\Concerns\ShapesAudience;
use Tests\Concerns\SqliteBindLimit;
use Tests\TestCase;

class BroadcastCommentToCoCommentersTest extends TestCase
{
    use ReadsBroadcasts;
    use RefreshDatabase;
    use ShapesAudience;
    use SqliteBindLimit;

    private GroupTopic $topic;

    private Member $commenter;

    protected function setUp(): void
    {
        parent::setUp();

        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $this->joined($group)->getKey()]);
        $this->commenter = $this->joined($group);
    }

    private function coCommenter(?Member $member = null): Member
    {
        $member = $this->joined($this->topic->group, $member);
        $this->comment($member);

        return $member;
    }

    private function comment(Member $by): GroupTopicComment
    {
        return $this->topic->comments()->create([
            'member_id' => $by->getKey(),
            'number' => (int) $this->topic->comments()->max('number') + 1,
            'body' => 'a comment',
        ]);
    }

    /** @return list<string> */
    private function told(Member $member): array
    {
        return $this->channelsTold($member, TopicCommentedNotification::class);
    }

    private function postComment(): GroupTopicComment
    {
        return app(CreateTopicComment::class)($this->commenter, $this->topic, 'hello');
    }

    public function test_each_co_commenter_gets_the_channels_they_chose_for_a_related_comment(): void
    {
        Notification::fake();
        $default = $this->coCommenter();
        $noMail = $this->coCommenter();
        $noMail->setNotificationSetting(NotificationKind::GroupTopicRelatedNewPost, NotificationChannel::Mail, false);
        $noWeb = $this->coCommenter();
        $noWeb->setNotificationSetting(NotificationKind::GroupTopicRelatedNewPost, NotificationChannel::Web, false);
        $noReplies = $this->coCommenter();
        $noReplies->setNotificationSetting(NotificationKind::GroupTopicReplyNewPost, NotificationChannel::Mail, false);
        $ai = $this->coCommenter(Member::factory()->aiAccount($default)->create());

        $this->postComment();

        $this->assertSame(['mail', 'database'], $this->told($default));
        $this->assertSame(['database'], $this->told($noMail));
        $this->assertSame(['mail'], $this->told($noWeb));
        $this->assertSame(['mail', 'database'], $this->told($noReplies));
        $this->assertSame(['database'], $this->told($ai));
        Notification::assertNotSentTo([$default, $noMail, $noWeb, $noReplies, $ai], TopicCommentBroadcastNotification::class);
    }

    public function test_the_mail_is_in_each_members_language(): void
    {
        Notification::fake();
        $japanese = $this->coCommenter(Member::factory()->create(['locale' => 'ja']));
        $english = $this->coCommenter(Member::factory()->create(['locale' => 'en']));

        $this->postComment();

        foreach ([[$japanese, 'ja'], [$english, 'en']] as [$member, $locale]) {
            Notification::assertSentTo(
                $member,
                TopicCommentedNotification::class,
                fn (TopicCommentedNotification $sent): bool => $sent->locale === $locale && $sent->reason === CommentReason::Related,
            );
        }
    }

    public function test_whoever_may_no_longer_hear_of_it_when_the_job_runs_is_left_out(): void
    {
        Notification::fake();
        Bus::fake([BroadcastCommentToCoCommenters::class, BroadcastTopicCommentPosted::class]);
        $still = $this->coCommenter();
        $banned = $this->coCommenter();
        $blocking = $this->coCommenter();
        $left = $this->coCommenter();

        $this->postComment();
        $banned->forceFill(['is_login_rejected' => true])->save();
        $this->block($blocking, $this->commenter);
        DB::table('group_members')->where('member_id', $left->getKey())->delete();
        $this->runJob();

        $this->assertSame(['mail', 'database'], $this->told($still));
        foreach ([$banned, $blocking, $left] as $member) {
            $this->assertSame([], $this->told($member));
        }
    }

    public function test_nobody_is_told_once_the_feature_is_off(): void
    {
        Notification::fake();
        Bus::fake([BroadcastCommentToCoCommenters::class, BroadcastTopicCommentPosted::class]);
        $other = $this->coCommenter();

        $this->postComment();
        $this->setSnsSetting(Feature::GroupTopic->settingKey(), false);
        $this->runJob();

        $this->assertSame([], $this->told($other));
    }

    public function test_a_comment_deleted_before_the_job_runs_fails_no_job(): void
    {
        config(['queue.default' => 'database']);
        $this->topic->update(['member_id' => null]);
        $other = $this->coCommenter();

        $comment = $this->postComment();
        $this->topic->comments()->whereKey($comment->getKey())->delete();
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024]);

        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(0, $other->notifications()->count());
    }

    public function test_the_request_costs_the_same_however_many_have_commented(): void
    {
        config(['queue.default' => 'database']);
        $this->postComment(); // reads what the later ones find in memory
        $costs = [];
        foreach ([2, 6] as $more) {
            for ($i = 0; $i < $more; $i++) {
                $this->coCommenter();
            }
            $costs[] = $this->countApplicationQueries(fn () => $this->postComment());
        }

        $this->assertSame($costs[0], $costs[1]);
    }

    public function test_a_thread_of_more_than_999_commenters_is_told_whole(): void
    {
        Notification::fake();
        $ids = $this->manyMembers(1000, $this->topic->group);
        foreach (array_chunk($ids, 100) as $n => $some) {
            GroupTopicComment::query()->insert(array_map(fn (int $id, int $i): array => [
                'group_topic_id' => $this->topic->getKey(), 'member_id' => $id, 'number' => $n * 100 + $i + 1,
                'body' => 'x', 'created_at' => now(), 'updated_at' => now(),
            ], $some, array_keys($some)));
        }

        Bus::fake([BroadcastTopicCommentPosted::class]);
        $this->withinSqliteBindLimit(fn () => $this->postComment());

        Notification::assertSentTimes(TopicCommentedNotification::class, 1001);
        $this->assertDatabaseCount('notifications', 1000);
    }

    private function runJob(): void
    {
        $job = Bus::dispatched(BroadcastCommentToCoCommenters::class)->sole();
        app()->call([unserialize(serialize($job)), 'handle']);
    }
}
