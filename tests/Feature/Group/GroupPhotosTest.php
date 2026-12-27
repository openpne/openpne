<?php

namespace Tests\Feature\Group;

use App\Features\Group\GroupPhotoSource;
use App\Features\Group\Queries\GroupPhotos;
use App\Features\GroupTopic\GroupTopicCommentThread;
use App\Features\GroupTopic\TopicReadAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventCommentImage;
use App\Models\GroupEventImage;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\GroupTopicCommentImage;
use App\Models\GroupTopicImage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** What is shown of each file goes through the serializer of the strip on the group's page, and is pinned in GroupPageTest. */
class GroupPhotosTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->group = Group::factory()->create();
        $this->member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->member->getKey()]);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @param  array<string, mixed>  $with
     * @return T
     */
    private function write(string $class, string $at, array $with = [], int $pictures = 1): Model
    {
        [$alias, $image, $key] = match ($class) {
            GroupMessage::class => ['groupMessage', GroupMessageImage::class, 'group_message_id'],
            GroupTopic::class => ['groupTopic', GroupTopicImage::class, 'post_id'],
            GroupTopicComment::class => ['groupTopicComment', GroupTopicCommentImage::class, 'post_id'],
            GroupEvent::class => ['groupEvent', GroupEventImage::class, 'post_id'],
            GroupEventComment::class => ['groupEventComment', GroupEventCommentImage::class, 'post_id'],
        };
        $isComment = in_array($class, [GroupTopicComment::class, GroupEventComment::class], true);
        $post = $class::factory()->create([
            ...($isComment ? [] : ['group_id' => $this->group->getKey()]),
            'member_id' => $this->member->getKey(), 'created_at' => $at, ...$with,
        ]);
        for ($number = 1; $number <= $pictures; $number++) {
            $file = File::factory()->create(['related_entity_type' => $alias, 'related_entity_id' => $post->getKey()]);
            $image::factory()->create([$key => $post->getKey(), 'file_id' => $file->getKey(), 'number' => $number]);
        }

        return $post;
    }

    private function open(?Member $viewer = null, ?string $before = null): TestResponse
    {
        return $this->actingAs($viewer ?? $this->member)
            ->get("/groups/{$this->group->getKey()}/photos".($before === null ? '' : '?before='.urlencode($before)));
    }

    /** @return list<string> */
    private function hrefs(TestResponse $response): array
    {
        return array_column($response->assertOk()->inertiaProps('photos.data'), 'href');
    }

    private function older(TestResponse $response): ?string
    {
        return $response->viewData('page')['scrollProps']['photos']['nextPage'];
    }

    public function test_every_kind_of_post_brings_its_pictures_newest_first_and_leads_back_to_itself(): void
    {
        $topic = $this->write(GroupTopic::class, '2026-08-01 10:00:00');
        $event = $this->write(GroupEvent::class, '2026-08-02 10:00:00', pictures: 2);
        $onTopic = $this->write(GroupTopicComment::class, '2026-08-03 10:00:00', ['group_topic_id' => $topic->getKey()]);
        $onEvent = $this->write(GroupEventComment::class, '2026-08-04 10:00:00', ['group_event_id' => $event->getKey()]);
        $message = $this->write(GroupMessage::class, '2026-08-05 10:00:00');
        // Without a picture, and in another group.
        $this->write(GroupMessage::class, '2026-08-06 10:00:00', pictures: 0);
        $this->write(GroupMessage::class, '2026-08-06 10:00:00', ['group_id' => Group::factory()->create()->getKey()]);

        $response = $this->open();

        $this->assertSame([
            "/groups/{$this->group->getKey()}/talk?m={$message->getKey()}",
            "/events/{$event->getKey()}#comment-{$onEvent->getKey()}",
            "/topics/{$topic->getKey()}#comment-{$onTopic->getKey()}",
            "/events/{$event->getKey()}",
            "/events/{$event->getKey()}",
            "/topics/{$topic->getKey()}",
        ], $this->hrefs($response));
        $this->assertSame(['talk', 'eventComment', 'topicComment', 'event', 'event', 'topic'], array_column($response->inertiaProps('photos.data'), 'source'));
        $this->assertNull($this->older($response));
    }

    public function test_a_comment_further_down_is_linked_on_the_page_that_holds_it(): void
    {
        $topic = $this->write(GroupTopic::class, '2026-08-01 10:00:00', pictures: 0);
        $comment = $this->write(GroupTopicComment::class, '2026-08-01 11:00:00', ['group_topic_id' => $topic->getKey()]);
        $newer = fn (int $count) => GroupTopicComment::factory()->count($count)->create(['group_topic_id' => $topic->getKey(), 'member_id' => $this->member->getKey()]);

        $newer(GroupTopicCommentThread::SIZE - 1);
        $this->assertSame(["/topics/{$topic->getKey()}#comment-{$comment->getKey()}"], $this->hrefs($this->open()));

        $newer(1);
        $this->assertSame([$href = "/topics/{$topic->getKey()}?page=2#comment-{$comment->getKey()}"], $this->hrefs($this->open()));
        $this->assertContains($comment->getKey(), array_column($this->get($href)->assertOk()->inertiaProps('thread.comments'), 'id'));
    }

    public function test_paging_shows_each_post_once_when_sources_share_a_second_and_an_id(): void
    {
        $expected = 0;
        for ($i = 0; $i < 14; $i++) {
            $topic = $this->write(GroupTopic::class, '2026-08-01 10:00:00');
            $event = $this->write(GroupEvent::class, '2026-08-01 10:00:00');
            $this->write(GroupMessage::class, '2026-08-01 10:00:00');
            $this->write(GroupTopicComment::class, '2026-08-01 10:00:00', ['group_topic_id' => $topic->getKey()]);
            $this->write(GroupEventComment::class, '2026-08-01 10:00:00', ['group_event_id' => $event->getKey()]);
            $expected += 5;
        }

        $seen = [];
        $before = null;
        $pages = 0;
        do {
            $response = $this->open(before: $before);
            $seen = [...$seen, ...$this->hrefs($response)];
            $before = $this->older($response);
        } while ($before !== null && ++$pages < 5);

        $this->assertCount($expected, $seen);
        $this->assertCount($expected, array_unique($seen));
        $this->assertSame(2, $pages, 'three pages of up to thirty posts');
    }

    public function test_the_newest_are_found_also_below_the_posts_gone_through_first(): void
    {
        $old = $this->write(GroupMessage::class, '2026-08-01 10:00:00');
        $tied = $this->write(GroupMessage::class, '2026-08-02 10:00:00');
        for ($i = 0; $i < 3; $i++) {
            $this->write(GroupMessage::class, '2026-08-02 10:00:00', pictures: 0);
        }
        $newest = fn (int $posts, int $window): array => array_map(
            fn (Model $post) => $post->getKey(),
            app(GroupPhotos::class)->newest($this->group, GroupPhotoSource::Talk, $posts, $window),
        );

        $this->assertSame([$tied->getKey(), $old->getKey()], $newest(8, 2));
        $this->assertSame([$tied->getKey()], $newest(1, 2));
        $this->assertSame([$tied->getKey(), $old->getKey()], $newest(8, 2000));
    }

    public function test_a_deleted_post_takes_its_pictures_along(): void
    {
        $topic = $this->write(GroupTopic::class, '2026-08-01 10:00:00');
        $comment = $this->write(GroupTopicComment::class, '2026-08-02 10:00:00', ['group_topic_id' => $topic->getKey()]);
        $kept = $this->write(GroupMessage::class, '2026-08-03 10:00:00');
        $this->assertCount(3, $this->hrefs($this->open()));

        $this->post("/topics/comments/{$comment->getKey()}/delete")->assertRedirect();
        $this->assertCount(2, $this->hrefs($this->open()));

        $this->post("/topics/{$topic->getKey()}/delete")->assertRedirect();
        $this->assertSame(["/groups/{$this->group->getKey()}/talk?m={$kept->getKey()}"], $this->hrefs($this->open()));
    }

    public function test_only_who_may_read_the_group_gets_the_page(): void
    {
        $this->write(GroupMessage::class, '2026-08-01 10:00:00');
        $outsider = Member::factory()->create();

        $this->group->forceFill(['topic_read_access' => TopicReadAccess::Everyone])->save();
        $this->assertCount(1, $this->hrefs($this->open($outsider)));

        $this->group->forceFill(['topic_read_access' => TopicReadAccess::MembersOnly])->save();
        $this->open($outsider)->assertNotFound();
        $this->assertCount(1, $this->hrefs($this->open()));

        auth()->logout();
        $this->get("/groups/{$this->group->getKey()}/photos")->assertRedirect('/login');
    }

    public function test_a_switched_off_board_keeps_its_pictures_and_its_comments_pictures_back(): void
    {
        $topic = $this->write(GroupTopic::class, '2026-08-01 10:00:00');
        $this->write(GroupTopicComment::class, '2026-08-02 10:00:00', ['group_topic_id' => $topic->getKey()]);
        $event = $this->write(GroupEvent::class, '2026-08-03 10:00:00');

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTopicEnabled, false);
        $this->assertSame(["/events/{$event->getKey()}"], $this->hrefs($this->open()));

        $this->setSnsSetting(SnsSettingKey::FeatureGroupEventEnabled, false);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->open()->assertNotFound();
    }

    public function test_a_cursor_that_is_not_one_starts_from_the_newest(): void
    {
        $this->write(GroupMessage::class, '2026-08-01 10:00:00');

        foreach (['', 'x', '|talk', '2026-08-01T10:00:00+00:00|5', '2026-08-01T10:00:00+00:00|5|diary', '2026-08-01T10:00:00+00:00|x|talk', '2026-08-01T10:00:00+00:00|9223372036854775807|event', '2026-08-01T10:00:00+00:00|99999999999999999999|event'] as $before) {
            $this->assertCount(1, $this->hrefs($this->open(before: $before)), $before);
        }
        $this->actingAs($this->member)->get("/groups/{$this->group->getKey()}/photos?before[]=x")->assertOk();
    }

    /** @return array<string, int>|null null where the page was handed none */
    private function months(string $query = ''): ?array
    {
        $months = $this->actingAs($this->member)->get("/groups/{$this->group->getKey()}/photos{$query}", [
            'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'group/photos', 'X-Inertia-Partial-Data' => 'months',
        ])->assertOk()->json('props.months');

        return $months === null ? null : array_column(array_map(fn (array $m): array => ["{$m['year']}-{$m['month']}", $m['count']], $months), 1, 0);
    }

    public function test_the_months_count_the_pictures_of_every_open_section_on_the_sites_clock(): void
    {
        date_default_timezone_set('Asia/Tokyo');
        try {
            $topic = $this->write(GroupTopic::class, '2026-05-10 10:00:00', pictures: 2);
            $event = $this->write(GroupEvent::class, '2026-05-11 10:00:00');
            // The first hours of June and the last of May, all of them May in UTC.
            $june = $this->write(GroupMessage::class, '2026-06-01 00:00:00');
            $may = $this->write(GroupMessage::class, '2026-05-31 23:59:59');
            $this->write(GroupTopicComment::class, '2026-06-01 08:00:00', ['group_topic_id' => $topic->getKey()]);
            $this->write(GroupEventComment::class, '2027-01-01 00:00:00', ['group_event_id' => $event->getKey()]);
            $this->write(GroupMessage::class, '2026-07-01 10:00:00', pictures: 0);
            $this->write(GroupMessage::class, '2026-08-01 10:00:00', ['group_id' => Group::factory()->create()->getKey()]);

            $this->assertSame(['2027-1' => 1, '2026-6' => 2, '2026-5' => 4], $this->months());
            $this->assertNull($this->open()->inertiaProps('months'));

            $hrefs = $this->hrefs($this->month('2026-05'));
            $this->assertCount(4, $hrefs);
            $this->assertStringEndsWith("m={$may->getKey()}", $hrefs[0]);
            $this->assertStringEndsWith("m={$june->getKey()}", $this->hrefs($this->month('2026-06'))[1]);

            $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
            $this->assertSame(['2027-1' => 1, '2026-6' => 1, '2026-5' => 3], $this->months());
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    public function test_a_group_without_a_post_has_no_month(): void
    {
        $this->assertSame([], $this->months());
    }

    public function test_a_month_opens_the_list_at_its_end_and_goes_on_to_older_ones(): void
    {
        $this->write(GroupMessage::class, '2026-04-01 10:00:00');
        for ($i = 1; $i <= 31; $i++) {
            $this->write(GroupMessage::class, sprintf('2026-05-%02d 10:00:00', $i));
        }
        $this->write(GroupMessage::class, '2026-07-01 10:00:00');

        $first = $this->month('2026-05');
        $this->assertCount(30, $this->hrefs($first));
        $this->assertStringStartsWith('2026-05-31', $first->inertiaProps('photos.data.0.at'));
        $rest = $this->actingAs($this->member)->get("/groups/{$this->group->getKey()}/photos?month=2026-05&before=".urlencode($this->older($first)));
        $this->assertSame(['2026-05-01', '2026-04-01'], array_map(fn (string $at): string => substr($at, 0, 10), array_column($rest->inertiaProps('photos.data'), 'at')));

        // One without a picture opens at the older ones, and one before them all, or none at all, at the newest.
        $this->assertStringStartsWith('2026-05-31', $this->month('2026-06')->inertiaProps('photos.data.0.at'));
        foreach (['2026-03', '2026-13', 'x', '', '9999-12'] as $month) {
            $this->assertStringStartsWith('2026-07-01', $this->month($month)->inertiaProps('photos.data.0.at'), $month);
        }
        $this->actingAs($this->member)->get("/groups/{$this->group->getKey()}/photos?month[]=2026-05")->assertOk();
    }

    public function test_a_month_ends_at_its_end_where_the_clocks_skip_its_first_midnight(): void
    {
        date_default_timezone_set('America/Asuncion');
        try {
            $this->write(GroupMessage::class, '2023-10-20 12:00:00');
            $this->write(GroupMessage::class, '2023-11-01 00:30:00');

            $this->assertCount(1, $this->hrefs($this->month('2023-10')));
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    private function month(string $month): TestResponse
    {
        return $this->actingAs($this->member)->get("/groups/{$this->group->getKey()}/photos?month={$month}");
    }

    public function test_the_number_of_queries_does_not_follow_the_number_of_posts(): void
    {
        $fill = function (int $times): void {
            for ($i = 0; $i < $times; $i++) {
                $topic = $this->write(GroupTopic::class, '2026-08-01 10:00:00');
                $event = $this->write(GroupEvent::class, '2026-08-01 10:00:00');
                $this->write(GroupMessage::class, '2026-08-01 10:00:00');
                $this->write(GroupTopicComment::class, '2026-08-01 10:00:00', ['group_topic_id' => $topic->getKey()]);
                $this->write(GroupEventComment::class, '2026-08-01 10:00:00', ['group_event_id' => $event->getKey()]);
            }
        };
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->open()->assertOk();

            return count(DB::getQueryLog());
        };

        $fill(1);
        $count();
        $one = $count();
        $fill(5);

        $this->assertSame($one, $count());
    }

    public function test_classic_which_has_no_such_page_is_sent_to_the_group(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);

        $this->open()->assertRedirect("/groups/{$this->group->getKey()}");
    }
}
