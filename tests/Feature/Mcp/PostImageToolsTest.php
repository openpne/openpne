<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Block\Actions\BlockMember;
use App\Features\GroupTopic\TopicReadAccess;
use App\Files\FileUploader;
use App\Files\ImageCache;
use App\Files\ImageTransform;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\McpTool;
use App\Mcp\Tools\ReadEventImagesTool;
use App\Mcp\Tools\ReadEventTool;
use App\Mcp\Tools\ReadTimelinePostImagesTool;
use App\Mcp\Tools\ReadTimelinePostTool;
use App\Mcp\Tools\ReadTopicImagesTool;
use App\Mcp\Tools\ReadTopicTool;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\Visibility;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

/** The picture tools of the timeline, topics and events; what all of them share is tested on diaries and talk. */
class PostImageToolsTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('image_cache');
        $this->setSnsSetting(Feature::Timeline->settingKey(), true);
        $this->setSnsSetting(Feature::GroupEvent->settingKey(), true);
    }

    /** @return array<string, array{class-string<McpTool>, string, class-string<GroupTopic|GroupEvent>, class-string<GroupTopicComment|GroupEventComment>, Feature, class-string<McpTool>}> */
    public static function boards(): array
    {
        return [
            'topic' => [ReadTopicImagesTool::class, 'topic', GroupTopic::class, GroupTopicComment::class, Feature::GroupTopic, ReadTopicTool::class],
            'event' => [ReadEventImagesTool::class, 'event', GroupEvent::class, GroupEventComment::class, Feature::GroupEvent, ReadEventTool::class],
        ];
    }

    private function acting(Member $member): Member
    {
        return Sanctum::actingAs($member, McpAbilities::granted(readOnly: true));
    }

    private function boardPost(string $model, Group $group): GroupTopic|GroupEvent
    {
        return $model::factory()->create(['group_id' => $group->getKey()]);
    }

    private function commentOn(GroupTopic|GroupEvent $post, string $model): GroupTopicComment|GroupEventComment
    {
        return $model::factory()->create([$post->comments()->getForeignKeyName() => $post->getKey()]);
    }

    private function attach(TimelinePost|GroupTopic|GroupEvent|GroupTopicComment|GroupEventComment $post, int $number, int $width = 80, int $height = 40): File
    {
        $file = app(FileUploader::class)->store(
            UploadedFile::fake()->image("shot{$number}.png", $width, $height),
            $post->getMorphClass(),
            (int) $post->getKey(),
        );
        $post->images()->create(['file_id' => $file->getKey(), 'number' => $number]);

        return $file;
    }

    private function attachPdf(TimelinePost|GroupTopic|GroupEvent $post, int $number): void
    {
        $post->images()->create(['number' => $number, 'file_id' => File::factory()->create([
            'type' => 'application/pdf',
            'related_entity_type' => $post->getMorphClass(),
            'related_entity_id' => $post->getKey(),
        ])->getKey()]);
    }

    private function wire(File $file): string
    {
        return base64_encode(app(ImageCache::class)->bytes($file, ImageTransform::fromGeometry('w640_h640'), 'png'));
    }

    /**
     * @param  class-string<McpTool>  $tool
     * @param  array<string, mixed>  $arguments
     * @param  list<File>  $expected
     */
    private function assertPictures(string $tool, array $arguments, array $expected): TestResponse
    {
        $response = OpenPneServer::tool($tool, $arguments)->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json->count('images', count($expected))->etc());

        foreach ($expected as $file) {
            $response->assertSee($this->wire($file));
        }

        return $response;
    }

    /** @param  class-string<McpTool>  $tool */
    private function assertRefused(string $tool, array $arguments, string $message, File ...$secrets): void
    {
        $response = OpenPneServer::tool($tool, $arguments)->assertHasErrors([$message]);

        foreach ($secrets as $secret) {
            $response->assertDontSee($this->wire($secret));
        }
    }

    #[DataProvider('boards')]
    public function test_a_board_posts_pictures_and_a_comments_are_read_apart(string $tool, string $kind, string $model, string $comments, Feature $feature, string $reader): void
    {
        $group = $this->group();
        $post = $this->boardPost($model, $group);
        $own = [$this->attach($post, 1, 800, 400), $this->attach($post, 3, 400, 800)];
        $this->attachPdf($post, 2);
        $comment = $this->commentOn($post, $comments);
        $onComment = $this->attach($comment, 2, 900, 300);
        $this->acting(Member::factory()->create());

        $this->assertPictures($tool, [$kind.'_id' => $post->getKey()], $own)
            ->assertDontSee($this->wire($onComment))
            ->assertStructuredContent(fn ($json) => $json->where('images.0.number', 1)->where('images.0.width', 640)->where('images.1.number', 3)->etc());
        $this->assertPictures($tool, [$kind.'_id' => $post->getKey(), 'number' => 3], [$own[1]])->assertDontSee($this->wire($own[0]));
        $this->assertPictures($tool, [$kind.'_id' => $post->getKey(), 'comment_id' => $comment->getKey(), 'number' => 2], [$onComment]);
        $this->assertPictures($tool, [$kind.'_id' => $post->getKey(), 'comment_id' => $comment->getKey(), 'image_id' => $comment->images()->sole()->getKey()], [$onComment]);
        $this->assertRefused($tool, [$kind.'_id' => $post->getKey(), 'number' => 2], 'No such group');

        // The counts a caller goes by are those of the tool it read the post with.
        OpenPneServer::tool($reader, [$kind.'_id' => $post->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where($kind.'.imageCount', 2)->where($kind.'.comments.0.imageCount', 1)->etc());
    }

    #[DataProvider('boards')]
    public function test_a_board_closed_to_the_caller_and_a_comment_of_another_post_never_yield_their_pictures(string $tool, string $kind, string $model, string $comments, Feature $feature, string $reader): void
    {
        $closed = $this->boardPost($model, $this->group(TopicReadAccess::MembersOnly));
        $secret = $this->attach($closed, 1, 800, 400);
        $closedComment = $this->commentOn($closed, $comments);
        $commentSecret = $this->attach($closedComment, 1, 300, 200);
        $open = $this->boardPost($model, $group = $this->group());
        $elsewhere = $this->commentOn($this->boardPost($model, $group), $comments);
        $strayed = $this->attach($elsewhere, 1, 200, 100);
        $this->acting(Member::factory()->create());

        foreach ([
            [$kind.'_id' => $closed->getKey()],
            [$kind.'_id' => $closed->getKey(), 'comment_id' => $closedComment->getKey()],
            [$kind.'_id' => $closed->getKey() + 9999],
            [$kind.'_id' => $open->getKey(), 'comment_id' => $closedComment->getKey()],
            [$kind.'_id' => $open->getKey(), 'comment_id' => $elsewhere->getKey()],
            [$kind.'_id' => $open->getKey(), 'comment_id' => $elsewhere->getKey() + 9999],
        ] as $arguments) {
            $this->assertRefused($tool, $arguments, 'No such group', $secret, $commentSecret, $strayed);
        }

        $this->acting($this->memberOf($closed->group));
        $this->assertPictures($tool, [$kind.'_id' => $closed->getKey()], [$secret]);
    }

    #[DataProvider('boards')]
    public function test_switching_a_board_off_takes_its_picture_tool_away(string $tool, string $kind, string $model, string $comments, Feature $feature, string $reader): void
    {
        $post = $this->boardPost($model, $this->group());
        $this->attach($post, 1);
        $this->acting(Member::factory()->create());
        $this->setSnsSetting($feature->settingKey(), false);

        $this->assertRefused($tool, [$kind.'_id' => $post->getKey()], 'not found');
    }

    public function test_a_timeline_post_and_a_reply_each_give_their_own_pictures(): void
    {
        $post = TimelinePost::factory()->create(['visibility' => Visibility::Members]);
        $own = [$this->attach($post, 1), $this->attach($post, 2, 400, 800)];
        $reply = TimelinePost::factory()->create(['in_reply_to_id' => $post->getKey(), 'visibility' => Visibility::Members]);
        $onReply = $this->attach($reply, 1, 900, 300);
        $this->acting(Member::factory()->create());

        $this->assertPictures(ReadTimelinePostImagesTool::class, ['timeline_post_id' => $post->getKey()], $own)->assertDontSee($this->wire($onReply));
        $this->assertPictures(ReadTimelinePostImagesTool::class, ['timeline_post_id' => $post->getKey(), 'number' => 2], [$own[1]]);
        $this->assertPictures(ReadTimelinePostImagesTool::class, ['timeline_post_id' => $reply->getKey()], [$onReply])->assertDontSee($this->wire($own[0]));

        OpenPneServer::tool(ReadTimelinePostTool::class, ['timeline_post_id' => $reply->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where('post.imageCount', 2)->where('post.replies.0.imageCount', 1)->etc());
    }

    public function test_a_timeline_thread_the_caller_may_not_read_never_yields_its_pictures(): void
    {
        $caller = Member::factory()->create();
        $blocker = Member::factory()->create();
        app(BlockMember::class)($blocker, $caller);
        $threads = [
            TimelinePost::factory()->create(['visibility' => Visibility::Friends]),
            TimelinePost::factory()->create(['visibility' => Visibility::Private]),
            TimelinePost::factory()->create(['visibility' => Visibility::Members, 'member_id' => $blocker->getKey()]),
        ];
        $this->acting($caller);

        foreach ($threads as $post) {
            $secret = $this->attach($post, 1);
            $reply = TimelinePost::factory()->create(['in_reply_to_id' => $post->getKey(), 'visibility' => Visibility::Members]);
            $onReply = $this->attach($reply, 1, 300, 200);

            foreach ([$post, $reply] as $asked) {
                $this->assertRefused(ReadTimelinePostImagesTool::class, ['timeline_post_id' => $asked->getKey()], 'No such timeline post', $secret, $onReply);
            }
        }
    }

    public function test_the_reply_of_someone_who_blocks_the_caller_never_yields_its_pictures_in_a_thread_they_may_read(): void
    {
        $caller = Member::factory()->create();
        $blocker = Member::factory()->create();
        app(BlockMember::class)($blocker, $caller);
        $post = TimelinePost::factory()->create(['visibility' => Visibility::Members]);
        $own = $this->attach($post, 1);
        $reply = TimelinePost::factory()->create(['in_reply_to_id' => $post->getKey(), 'visibility' => Visibility::Members, 'member_id' => $blocker->getKey()]);
        $secret = $this->attach($reply, 1, 900, 300);
        $this->acting($caller);

        $this->assertPictures(ReadTimelinePostImagesTool::class, ['timeline_post_id' => $post->getKey()], [$own]);
        $this->assertRefused(ReadTimelinePostImagesTool::class, ['timeline_post_id' => $reply->getKey()], 'No such timeline post', $secret);
    }

    public function test_switching_the_timeline_off_takes_its_picture_tool_away(): void
    {
        $post = TimelinePost::factory()->create(['visibility' => Visibility::Members]);
        $this->attach($post, 1);
        $this->acting(Member::factory()->create());
        $this->setSnsSetting(Feature::Timeline->settingKey(), false);

        $this->assertRefused(ReadTimelinePostImagesTool::class, ['timeline_post_id' => $post->getKey()], 'not found');
    }
}
