<?php

declare(strict_types=1);

namespace Tests\Feature\Stickers;

use App\Features\Stickers\Actions\DeleteSticker;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ReadDiaryTool;
use App\Mcp\Tools\ReadEventTool;
use App\Mcp\Tools\ReadTimelinePostTool;
use App\Mcp\Tools\ReadTopicTool;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\Sticker;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A sticker sent as a comment on a diary, a topic or an event, or as a reply on the timeline (docs/internals/stickers.md). */
class CommentStickerTest extends TestCase
{
    use RefreshDatabase;

    private Member $author;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->author = Member::factory()->create();
        $this->group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->author->getKey()]);
    }

    /** @return array<string, array{string}> */
    public static function places(): array
    {
        return ['diary' => ['diary'], 'topic' => ['topic'], 'event' => ['event'], 'timeline' => ['timeline']];
    }

    /** @return array<string, array{string, string, string}> */
    public static function commentPlaces(): array
    {
        return [
            'diary' => ['diary', 'diary_comments', 'diary.comment.delete.show'],
            'topic' => ['topic', 'group_topic_comments', 'group.topics.comment.delete.show'],
            'event' => ['event', 'group_event_comments', 'group.events.comment.delete.show'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function boards(): array
    {
        return ['topic' => ['topic'], 'event' => ['event']];
    }

    #[DataProvider('places')]
    public function test_words_and_a_picture_are_sent_and_drawn(string $place): void
    {
        $post = $this->thread($place);
        $sticker = Sticker::factory()->create(['name' => 'Rice ball']);

        $this->send($place, $post, ['body' => 'Nice', 'sticker' => 'pop'])->assertSessionHasNoErrors()->assertRedirect();
        $this->send($place, $post, ['body' => 'what the client says', 'sticker' => "picture:{$sticker->getKey()}"])->assertSessionHasNoErrors()->assertRedirect();
        $this->send($place, $post, ['body' => 'typed'])->assertSessionHasNoErrors();

        $this->assertSame([['Nice', 'pop', false], ['Rice ball', null, true], ['typed', null, false]], $this->drawn($place, $post));
        config(['openpne.surface_mode' => 'classic_default']);
        $this->get($this->page($place, $post))->assertOk()
            ->assertSeeText('Nice')
            ->assertSee('class="pictureSticker"', false)
            ->assertSee('alt="Rice ball"', false);
    }

    #[DataProvider('places')]
    public function test_a_look_that_cannot_be_used_sends_the_words_and_such_a_picture_sends_nothing(string $place): void
    {
        $post = $this->thread($place);
        $elsewhere = Sticker::factory()->create(['group_id' => Group::factory()->create()->getKey()]);

        $this->send($place, $post, ['body' => 'Nice', 'sticker' => 'no-such-look'])->assertSessionHasNoErrors();
        $this->send($place, $post, ['body' => str_repeat('a', 13), 'sticker' => 'pop'])->assertSessionHasNoErrors();
        $this->send($place, $post, ['body' => 'Nice', 'sticker' => 'pop', 'poll' => ['question' => 'Q', 'options' => ['a', 'b'], 'multiple' => false, 'names' => true]])->assertSessionHasNoErrors();
        foreach ([$elsewhere->getKey(), Sticker::factory()->create(['is_enabled' => false])->getKey(), 999999] as $id) {
            $this->send($place, $post, ['body' => 'x', 'sticker' => "picture:{$id}"])->assertSessionHasErrors('sticker');
        }

        $this->assertSame([['Nice', null, false], [str_repeat('a', 13), null, false], ['Nice', null, false]], $this->drawn($place, $post));
    }

    #[DataProvider('places')]
    public function test_with_stickers_switched_off_none_is_offered_or_sent_and_a_sent_one_stays(string $place): void
    {
        $post = $this->thread($place);
        $sticker = Sticker::factory()->create(['name' => 'Rice ball']);
        $this->send($place, $post, ['body' => 'x', 'sticker' => "picture:{$sticker->getKey()}"]);
        $this->get($this->page($place, $post))->assertInertia(fn (Assert $page) => $page->where('stickers.pictures.site.0.name', 'Rice ball'));

        $this->setSnsSetting(SnsSettingKey::FeatureStickersEnabled, false);
        $this->get($this->page($place, $post))->assertInertia(fn (Assert $page) => $page->where('stickers', null));
        $this->send($place, $post, ['body' => 'x', 'sticker' => "picture:{$sticker->getKey()}"])->assertSessionHasErrors('sticker');

        $this->assertSame([['Rice ball', null, true]], $this->drawn($place, $post));
    }

    #[DataProvider('places')]
    public function test_a_picture_deleted_between_the_pick_and_the_insert_is_refused(string $place): void
    {
        $post = $this->thread($place);
        $sticker = Sticker::factory()->create();
        Sticker::retrieved(function (Sticker $read) use ($sticker): void {
            if ($read->is($sticker)) {
                DB::table('stickers')->where('id', $sticker->getKey())->delete();
            }
        });

        $this->send($place, $post, ['body' => 'x', 'sticker' => "picture:{$sticker->getKey()}"])->assertSessionHasErrors('sticker');

        $this->assertSame([], $this->drawn($place, $post));
    }

    #[DataProvider('places')]
    public function test_a_deleted_picture_leaves_its_name(string $place): void
    {
        $post = $this->thread($place);
        $sticker = Sticker::factory()->create(['name' => 'Rice ball']);
        $this->send($place, $post, ['body' => 'x', 'sticker' => "picture:{$sticker->getKey()}"]);

        app(DeleteSticker::class)($sticker);

        $this->assertSame([['Rice ball', null, false]], $this->drawn($place, $post));
    }

    #[DataProvider('boards')]
    public function test_a_groups_own_are_offered_on_its_board_to_who_may_comment(string $place): void
    {
        $post = $this->thread($place);
        $ours = Sticker::factory()->create(['group_id' => $this->group->getKey(), 'name' => 'ours']);
        Sticker::factory()->create(['group_id' => Group::factory()->create()->getKey()]);
        $page = $this->page($place, $post);

        $this->actingAs($this->author)->get($page)->assertInertia(fn (Assert $p) => $p
            ->where('stickers.pictures.group', fn ($group) => $group->pluck('name')->all() === ['ours'])
            ->where('stickers.manageUrl', null));
        $this->send($place, $post, ['body' => 'x', 'sticker' => "picture:{$ours->getKey()}"])->assertSessionHasNoErrors();
        $this->assertSame([['ours', null, true]], $this->drawn($place, $post));

        $admin = Member::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $this->group->getKey(), 'member_id' => $admin->getKey()]);
        $this->actingAs($admin)->get($page)->assertInertia(fn (Assert $p) => $p->where('stickers.manageUrl', "/groups/{$this->group->getKey()}/stickers"));

        $outsider = Member::factory()->create();
        $this->actingAs($outsider)->get($page)->assertInertia(fn (Assert $p) => $p->where('stickers', null));
        foreach ([$ours->getKey(), 999999] as $id) {
            $this->post($this->address($place, $post), ['body' => 'x', 'sticker' => "picture:{$id}"])->assertNotFound();
        }
    }

    public function test_a_sticker_on_an_event_leaves_participation_as_it_is(): void
    {
        $event = $this->thread('event');

        $this->send('event', $event, ['body' => 'Nice', 'sticker' => 'pop']);

        $this->assertFalse($event->isParticipant($this->author));
    }

    public function test_a_picture_with_a_file_is_refused(): void
    {
        $sticker = Sticker::factory()->create();

        $this->send('diary', $this->thread('diary'), ['body' => 'x', 'sticker' => "picture:{$sticker->getKey()}", 'images' => [UploadedFile::fake()->image('a.png', 40, 40)]])->assertSessionHasErrors('sticker');
    }

    public function test_a_guest_reading_a_web_public_diary_sees_the_picture_and_is_offered_none(): void
    {
        $diary = $this->thread('diary', Visibility::Open);
        $sticker = Sticker::factory()->create(['name' => 'Rice ball']);
        $this->send('diary', $diary, ['body' => 'x', 'sticker' => "picture:{$sticker->getKey()}"]);
        auth()->logout();

        $this->get("/diary/{$diary->getKey()}")->assertInertia(fn (Assert $page) => $page
            ->where('stickers', null)
            ->has('thread.comments.0.stickerPicture.fitSources'));
        $this->assertTrue(app('Illuminate\Contracts\Auth\Access\Gate')->forUser(null)->allows('view', $sticker->file->refresh()));
    }

    public function test_an_edited_reply_stays_a_sticker_while_its_words_fit_and_a_picture_is_not_edited(): void
    {
        $post = $this->thread('timeline');
        $sticker = Sticker::factory()->create();
        $this->send('timeline', $post, ['body' => 'Nice', 'sticker' => 'pop']);
        $this->send('timeline', $post, ['body' => 'x', 'sticker' => "picture:{$sticker->getKey()}"]);
        [$words, $picture] = $post->replies()->get()->all();
        $edit = fn (TimelinePost $reply, string $body): TestResponse => $this->postJson("/timeline/update/{$reply->getKey()}", ['body' => $body]);

        $edit($words, 'Good')->assertOk()->assertJsonPath('post.sticker', 'pop');
        $edit($words, 'Longer than a sticker')->assertOk()->assertJsonPath('post.sticker', null);
        $edit($words, 'Good')->assertOk()->assertJsonPath('post.sticker', null);
        $edit($picture, 'mine')->assertNotFound();
        $this->get("/timeline/{$post->getKey()}")->assertInertia(fn (Assert $page) => $page
            ->where('replies.data.0.canEdit', true)
            ->where('replies.data.1.canEdit', false));
    }

    #[DataProvider('places')]
    public function test_the_ai_tools_say_what_a_comment_was(string $place): void
    {
        $post = $this->thread($place);
        $this->send($place, $post, ['body' => 'Nice', 'sticker' => 'pop']);
        $this->send($place, $post, ['body' => 'x', 'sticker' => 'picture:'.Sticker::factory()->create()->getKey()]);
        [$tool, $argument, $rows] = match ($place) {
            'diary' => [ReadDiaryTool::class, 'diary_id', 'diary.comments'],
            'topic' => [ReadTopicTool::class, 'topic_id', 'topic.comments'],
            'event' => [ReadEventTool::class, 'event_id', 'event.comments'],
            'timeline' => [ReadTimelinePostTool::class, 'timeline_post_id', 'post.replies'],
        };

        Sanctum::actingAs($this->author, McpAbilities::granted(readOnly: true));
        OpenPneServer::tool($tool, [$argument => $post->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where("{$rows}.0.sticker", 'words')
            ->where("{$rows}.1.sticker", 'picture')
            ->etc());
    }

    private function thread(string $place, Visibility $visibility = Visibility::Members): Diary|GroupTopic|GroupEvent|TimelinePost
    {
        return match ($place) {
            'diary' => Diary::factory()->create(['visibility' => $visibility]),
            'topic' => GroupTopic::factory()->create(['group_id' => $this->group->getKey()]),
            'event' => GroupEvent::factory()->create(['group_id' => $this->group->getKey()]),
            'timeline' => TimelinePost::factory()->create(['visibility' => $visibility]),
        };
    }

    private function page(string $place, Model $post): string
    {
        return ['diary' => '/diary', 'topic' => '/topics', 'event' => '/events', 'timeline' => '/timeline'][$place]."/{$post->getKey()}";
    }

    private function address(string $place, Model $post): string
    {
        return $this->page($place, $post).['diary' => '/comment/create', 'topic' => '/comments', 'event' => '/comments', 'timeline' => '/reply'][$place];
    }

    /** @param array<string, mixed> $fields */
    private function send(string $place, Model $post, array $fields): TestResponse
    {
        return $this->actingAs($this->author)->post($this->address($place, $post), ['comment' => '1', ...$fields]);
    }

    #[DataProvider('places')]
    public function test_a_sticker_sent_from_a_page_of_the_version_before_does_not_reload_it_away(string $place): void
    {
        $post = $this->thread($place);
        $page = $this->page($place, $post);
        $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => 'before'];

        $this->send($place, $post, ['body' => 'Nice', 'sticker' => 'pop']);
        $this->get($page, $inertia)->assertOk()->assertJsonPath('version', 'before');
        // The next visit loads the new one, as an ordinary comment does at once.
        $this->get($page, $inertia)->assertConflict();
        $this->send($place, $post, ['body' => 'typed']);
        $this->get($page, $inertia)->assertConflict();
    }

    #[DataProvider('commentPlaces')]
    public function test_the_classic_page_that_asks_before_a_deletion_shows_the_picture(string $place, string $table, string $route): void
    {
        $this->send($place, $this->thread($place), ['body' => 'x', 'sticker' => 'picture:'.Sticker::factory()->create()->getKey()]);
        config(['openpne.surface_mode' => 'classic_default']);

        $this->get(route($route, (int) DB::table($table)->max('id')))->assertOk()->assertSee('class="pictureSticker"', false);
    }

    /** @return list<array{string, string|null, bool}> the words, the look and whether a picture is drawn, a row each */
    private function drawn(string $place, Model $post): array
    {
        $props = $this->actingAs($this->author)->get($this->page($place, $post))->inertiaProps();
        $rows = $place === 'timeline' ? $props['replies']['data'] : $props['thread']['comments'];

        return array_map(fn (array $row): array => [$row['body'], $row['sticker'], $row['stickerPicture'] !== null], $rows);
    }
}
