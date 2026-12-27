<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Group\GroupRole;
use App\Features\Reactions\ReactionVocabulary;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\AddReactionTool;
use App\Mcp\Tools\EditPostTool;
use App\Mcp\Tools\PostCommentTool;
use App\Mcp\Tools\ReadPostSourceTool;
use App\Mcp\Tools\RemoveReactionTool;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Sticker;
use App\Models\TimelinePost;
use App\Support\BodyFormat;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

/** The tools that name what they act on by `post_type` and `post_id`. */
class PostToolsTest extends McpTestCase
{
    private const NOT_REACTABLE = 'No such post — or it is not yours to do this with.';

    private const NOT_EDITABLE = 'No such post — or it is not one of yours that can be edited.';

    private Group $group;

    private Member $me;

    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Reactions, Feature::GroupEvent, Feature::Timeline] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, true);
        $this->group = $this->group();
        $this->me = $this->memberOf($this->group);
        $this->author = $this->memberOf($this->group);
        $this->acting($this->me);
    }

    private function acting(Member $member): void
    {
        Sanctum::actingAs($member, McpAbilities::granted(readOnly: false));
    }

    private function make(string $type, Member $author): Model
    {
        $by = ['member_id' => $author->getKey()];
        $in = [...$by, 'group_id' => $this->group->getKey()];
        $open = [...$by, 'visibility' => Visibility::Members];

        return match ($type) {
            'diary' => Diary::factory()->create($open),
            'diary-comment' => DiaryComment::factory()->create([...$by, 'diary_id' => $this->make('diary', $author)->getKey()]),
            'timeline-post' => TimelinePost::factory()->create($open),
            'timeline-reply' => TimelinePost::factory()->create([...$open, 'in_reply_to_id' => $this->make('timeline-post', $author)->getKey()]),
            'topic' => GroupTopic::factory()->create($in),
            'topic-comment' => GroupTopicComment::factory()->create([...$by, 'group_topic_id' => $this->make('topic', $author)->getKey()]),
            'event' => GroupEvent::factory()->create($in),
            'event-comment' => GroupEventComment::factory()->create([...$by, 'group_event_id' => $this->make('event', $author)->getKey()]),
            'talk-message' => GroupMessage::factory()->create($in),
        };
    }

    /** @param  array<string, mixed>  $arguments */
    private function on(string $tool, string $type, Model|int $post, array $arguments = []): TestResponse
    {
        return OpenPneServer::tool($tool, [
            'post_type' => $type === 'timeline-reply' ? 'timeline-post' : $type,
            'post_id' => $post instanceof Model ? $post->getKey() : $post,
            ...$arguments,
        ]);
    }

    /** @return array<string, array{string}> */
    public static function reactable(): array
    {
        return array_map(fn (string $type): array => [$type], array_combine(
            $types = ['diary', 'diary-comment', 'timeline-post', 'timeline-reply', 'topic', 'topic-comment', 'event', 'event-comment'],
            $types,
        ));
    }

    #[DataProvider('reactable')]
    public function test_a_reaction_goes_on_tells_the_author_and_comes_off(string $type): void
    {
        $post = $this->make($type, $this->author);
        $answer = fn (array $chips): array => [
            'postType' => $type === 'timeline-reply' ? 'timeline-post' : $type, 'postId' => $post->getKey(), 'reactions' => $chips,
        ];

        for ($i = 0; $i < 2; $i++) {
            $this->on(AddReactionTool::class, $type, $post, ['emoji' => ReactionVocabulary::LIKE])
                ->assertOk()->assertStructuredContent($answer([['emoji' => ReactionVocabulary::LIKE, 'count' => 1, 'mine' => true]]));
        }
        $this->assertDatabaseHas('reactions', [
            'reactable_type' => $post->getMorphClass(), 'reactable_id' => $post->getKey(), 'member_id' => $this->me->getKey(),
        ]);
        $this->assertSame(1, $this->author->notifications()->count());

        $this->on(RemoveReactionTool::class, $type, $post, ['emoji' => ReactionVocabulary::LIKE])->assertOk()->assertStructuredContent($answer([]));
        $this->assertDatabaseCount('reactions', 0);
    }

    #[DataProvider('reactable')]
    public function test_a_post_out_of_reach_answers_as_one_that_is_not_there_whatever_the_emoji(string $type): void
    {
        $post = $this->make($type, $this->author);
        // Leaving the group closes the boards, and the block closes the rest.
        $this->group->members()->where('member_id', $this->me->getKey())->delete();
        $this->author->blocksMade()->attach($this->me);

        foreach ([AddReactionTool::class, RemoveReactionTool::class] as $tool) {
            foreach ([$post, 999999] as $id) {
                $this->on($tool, $type, $id, ['emoji' => 'not an emoji at all'])->assertHasErrors([self::NOT_REACTABLE]);
            }
        }
    }

    public function test_only_the_sites_reactions_go_on(): void
    {
        $this->on(AddReactionTool::class, 'diary', $this->make('diary', $this->author), ['emoji' => "\u{1F980}"])->assertHasErrors(['emoji']);
        $this->assertDatabaseCount('reactions', 0);
    }

    public function test_a_kind_whose_unit_is_off_is_neither_offered_nor_taken(): void
    {
        $topic = $this->make('topic', $this->me);
        $this->setSnsSetting(Feature::GroupTopic->settingKey(), false);

        foreach ([AddReactionTool::class, PostCommentTool::class, EditPostTool::class, ReadPostSourceTool::class] as $tool) {
            $offered = app($tool)->toArray()['inputSchema']['properties']['post_type']['enum'];
            $this->assertNotContains('topic', $offered);
            $this->assertContains('timeline-post', $offered);
            $this->on($tool, 'topic', $topic, ['emoji' => ReactionVocabulary::LIKE, 'body' => 'x'])->assertHasErrors(['post type']);
        }
    }

    public function test_the_timeline_takes_no_words_while_posting_there_is_off(): void
    {
        $post = $this->make('timeline-post', $this->me);
        $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, false);

        foreach ([PostCommentTool::class, EditPostTool::class] as $tool) {
            $this->on($tool, 'timeline-post', $post, ['body' => 'x'])->assertHasErrors(['post type']);
        }
        $this->on(AddReactionTool::class, 'timeline-post', $post, ['emoji' => ReactionVocabulary::LIKE])->assertOk();
        $this->assertDatabaseCount('timeline_posts', 1);
    }

    #[DataProvider('commentable')]
    public function test_a_comment_is_posted_and_can_be_named_by_the_answer(string $on, string $as): void
    {
        $post = $this->make($on, $this->author);

        $this->on(PostCommentTool::class, $on, $post, ['body' => "  Two\nlines  "])
            ->assertOk()
            ->assertStructuredContent(function ($json) use (&$comment): void {
                $comment = $json->toArray()['comment'];
                $json->etc();
            });

        $this->assertSame([$as, "Two\nlines"], [$comment['postType'], $comment['body']]);
        $this->on(AddReactionTool::class, $comment['postType'], $comment['postId'], ['emoji' => ReactionVocabulary::LIKE])->assertOk();
        $this->assertGreaterThan(0, $this->author->notifications()->count());
    }

    /** @return array<string, array{string, string}> */
    public static function commentable(): array
    {
        return [
            'timeline post' => ['timeline-post', 'timeline-post'],
            'timeline reply' => ['timeline-reply', 'timeline-post'],
            'topic' => ['topic', 'topic-comment'],
            'event' => ['event', 'event-comment'],
        ];
    }

    public function test_a_reply_to_a_reply_joins_the_same_thread(): void
    {
        $reply = $this->make('timeline-reply', $this->author);

        $this->on(PostCommentTool::class, 'timeline-reply', $reply, ['body' => 'Me too'])->assertOk();

        $this->assertSame($reply->in_reply_to_id, TimelinePost::query()->latest('id')->first()->in_reply_to_id);
    }

    public function test_a_comment_on_an_event_does_not_join_it(): void
    {
        $event = $this->make('event', $this->author);

        $this->on(PostCommentTool::class, 'event', $event, ['body' => 'I am coming'])->assertOk();

        $this->assertSame(0, $event->participants()->count());
    }

    /** @return array<string, array{string}> */
    public static function commentedOn(): array
    {
        return array_map(static fn (array $case): array => [$case[0]], self::commentable());
    }

    #[DataProvider('commentedOn')]
    public function test_no_comment_is_left_where_the_member_could_not_leave_one(string $on): void
    {
        $post = $this->make($on, $this->author);
        $this->on(PostCommentTool::class, $on, $post, ['body' => " \n "])->assertHasErrors(['本文']);
        $this->on(PostCommentTool::class, $on, $post, ['body' => 'x', 'images' => ['data']])->assertHasErrors(['does not take pictures']);
        $this->group->members()->where('member_id', $this->me->getKey())->delete();
        $this->author->blocksMade()->attach($this->me);

        foreach ([$post, 999999] as $id) {
            $this->on(PostCommentTool::class, $on, $id, ['body' => 'x'])->assertHasErrors([self::NOT_REACTABLE]);
        }
        $this->assertDatabaseCount('group_topic_comments', 0);
        $this->assertDatabaseCount('group_event_comments', 0);
        $this->assertSame(0, TimelinePost::query()->where('member_id', $this->me->getKey())->count());
    }

    public function test_a_timeline_reply_is_measured_as_the_form_measures_it(): void
    {
        $post = $this->make('timeline-post', $this->author);

        $this->on(PostCommentTool::class, 'timeline-post', $post, ['body' => str_repeat('あ', 141)])->assertHasErrors(['本文']);
        $this->on(PostCommentTool::class, 'timeline-post', $post, ['body' => str_repeat('あ', 69)."\r\n".str_repeat('あ', 70)])->assertOk();
    }

    /** @return array<string, array{string}> */
    public static function editable(): array
    {
        return ['diary' => ['diary'], 'timeline post' => ['timeline-post'], 'timeline reply' => ['timeline-reply'], 'talk message' => ['talk-message'], 'topic' => ['topic'], 'event' => ['event']];
    }

    #[DataProvider('editable')]
    public function test_the_words_of_an_own_post_change_and_nobody_is_told(string $type): void
    {
        $post = $this->make($type, $this->me);

        $this->on(EditPostTool::class, $type, $post, ['body' => 'New words'])->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('post.body', 'New words')->etc());

        $this->assertSame('New words', $post->fresh()->body);
        $this->assertSame(0, $this->author->notifications()->count());
        $this->on(ReadPostSourceTool::class, $type, $post)->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('post.body', 'New words')->etc());
    }

    #[DataProvider('editable')]
    public function test_another_members_post_is_not_one_to_edit_even_for_the_groups_administrator(string $type): void
    {
        $post = $this->make($type, $this->author);
        GroupMember::query()->where('member_id', $this->me->getKey())->update(['role' => GroupRole::Admin]);

        foreach ([$post, 999999] as $id) {
            $this->on(EditPostTool::class, $type, $id, ['body' => 'x'])->assertHasErrors([self::NOT_EDITABLE]);
            $this->on(ReadPostSourceTool::class, $type, $id)->assertHasErrors([self::NOT_EDITABLE]);
        }
        $this->assertNotSame('x', $post->fresh()->body);
    }

    public function test_an_edit_keeps_the_markup_the_audience_and_the_part_it_does_not_name(): void
    {
        $diary = Diary::factory()->create([
            'member_id' => $this->me->getKey(), 'visibility' => Visibility::Private, 'format' => BodyFormat::Markdown, 'title' => 'Old', 'body' => '**bold**',
        ]);

        $this->on(ReadPostSourceTool::class, 'diary', $diary)->assertStructuredContent(['post' => [
            'postType' => 'diary', 'postId' => $diary->getKey(), 'title' => 'Old', 'body' => '**bold**', 'format' => 'markdown',
        ]]);
        $this->on(EditPostTool::class, 'diary', $diary, ['title' => 'New'])->assertOk();
        $diary->refresh();
        $this->assertSame(['New', '**bold**', BodyFormat::Markdown, Visibility::Private], [$diary->title, $diary->body, $diary->format, $diary->visibility]);

        $this->on(EditPostTool::class, 'diary', $diary, ['body' => '*thin*'])->assertOk();
        $diary->refresh();
        $this->assertSame(['New', '*thin*', BodyFormat::Markdown], [$diary->title, $diary->body, $diary->format]);

        $this->on(EditPostTool::class, 'diary', $diary, ['title' => ''])->assertOk();
        $this->assertSame(['', '*thin*'], [$diary->fresh()->title, $diary->fresh()->body]);
        $this->on(EditPostTool::class, 'diary', $diary, ['title' => 'New'])->assertOk();

        $this->on(EditPostTool::class, 'diary', $diary)->assertHasErrors(['本文']);
        $this->on(EditPostTool::class, 'diary', $diary, ['title' => 'x', 'body' => ' '])->assertHasErrors(['本文']);
        $this->assertSame('New', $diary->fresh()->title);
    }

    public function test_a_topic_keeps_a_title_and_a_talk_message_has_none(): void
    {
        $this->on(EditPostTool::class, 'topic', $this->make('topic', $this->me), ['title' => ' '])->assertHasErrors(['タイトル']);
        $this->on(EditPostTool::class, 'talk-message', $this->make('talk-message', $this->me), ['title' => 'x', 'body' => 'y'])->assertHasErrors(['This kind of post has no title.']);
    }

    #[DataProvider('mentioning')]
    public function test_a_mention_stays_with_its_text_and_goes_with_it(string $type): void
    {
        $post = $this->make($type, $this->me);
        $handle = '@'.$this->author->name;
        $post->update(['body' => 'Hi '.$handle]);
        $post->mentions()->create(['member_id' => $this->author->getKey(), 'offset' => 3, 'length' => mb_strlen($handle)]);

        $this->on(EditPostTool::class, $type, $post, ['body' => 'こんにちは '.$handle.' !'])->assertOk();
        $this->assertSame([6], $post->mentions()->pluck('offset')->map(fn ($offset): int => (int) $offset)->all());

        $this->on(EditPostTool::class, $type, $post, ['body' => 'Nobody'])->assertOk();
        $this->assertSame(0, $post->mentions()->count());
    }

    /**
     * @param  list<string>  $mentioned  in the order they stand in $before
     * @param  list<array{string, int}>  $expected
     */
    #[DataProvider('mentionEdits')]
    public function test_a_mention_never_lands_on_another_name(string $before, array $mentioned, string $after, array $expected): void
    {
        $post = $this->make('timeline-post', $this->me);
        $post->update(['body' => $before]);
        $names = [];
        $from = 0;
        foreach ($mentioned as $i => $name) {
            $member = Member::factory()->create(['name' => $name]);
            $names[$member->getKey()] = $name.($i > 0 && $mentioned[0] === $name ? ' (2)' : '');
            // Not the longer name that stands before it as plain text.
            $at = mb_strpos($before, '@'.$name, $from);
            if (str_contains(mb_substr($before, $at, 8), 'Annabel') && $name === 'Ann') {
                $at = mb_strpos($before, '@'.$name, $at + 1);
            }
            $post->mentions()->create(['member_id' => $member->getKey(), 'offset' => $at, 'length' => mb_strlen($name) + 1]);
            $from = $at + 1;
        }

        $this->on(EditPostTool::class, 'timeline-post', $post, ['body' => $after])->assertOk();

        $this->assertSame($expected, $post->mentions()->orderBy('offset')->get()->map(fn ($m): array => [$names[$m->member_id], (int) $m->offset])->all());
    }

    /** @return array<string, array{string, list<string>, string, list<array{string, int}>}> */
    public static function mentionEdits(): array
    {
        return [
            'the order changed' => ['@Ann and @Anna', ['Ann', 'Anna'], '@Anna and @Ann', [['Anna', 0], ['Ann', 10]]],
            'the shorter name taken out' => ['@Ann @Anna', ['Ann', 'Anna'], '@Anna', [['Anna', 0]]],
            'a longer name in its place' => ['hi @Ann', ['Ann'], 'hi @Annabel', []],
            'a longer name before it as plain text' => ['@Annabel left, @Ann stays', ['Ann'], '@Annabel left, @Ann stays!', [['Ann', 15]]],
            'a name that begins another with a space' => ['@Ann @Ann Lee', ['Ann', 'Ann Lee'], '@Ann Lee @Ann', [['Ann Lee', 0], ['Ann', 9]]],
            'into an address' => ['ask @Ann', ['Ann'], 'mail info@Ann.example', []],
            'a Japanese suffix that was there' => ['@花子さんへ', ['花子'], 'やあ、@花子さんへ', [['花子', 3]]],
            'a longer Japanese name' => ['@花 へ', ['花'], '@花子 へ', []],
            'two of one name, both there' => ['@Sato, @Sato', ['Sato', 'Sato'], 'To @Sato, @Sato', [['Sato', 3], ['Sato (2)', 10]]],
            'two of one name, one gone' => ['@Sato, then @Sato', ['Sato', 'Sato'], 'then @Sato', []],
            'the same name once more' => ['@Ann', ['Ann'], '@Ann @Ann', [['Ann', 0]]],
        ];
    }

    /** @return array<string, array{string}> */
    public static function mentioning(): array
    {
        return ['timeline post' => ['timeline-post'], 'talk message' => ['talk-message']];
    }

    public function test_a_talk_message_loses_its_words_only_beside_a_picture_and_a_picture_sticker_has_none(): void
    {
        $message = $this->make('talk-message', $this->me);
        $this->on(EditPostTool::class, 'talk-message', $message, ['body' => ''])->assertHasErrors(['本文']);

        GroupMessageImage::factory()->create(['group_message_id' => $message->getKey()]);
        $this->on(EditPostTool::class, 'talk-message', $message, ['body' => ''])->assertOk();
        $this->assertSame('', $message->fresh()->body);
        $this->on(EditPostTool::class, 'talk-message', $message)->assertHasErrors(['本文']);

        $sticker = GroupMessage::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->me->getKey(), 'sticker_id' => Sticker::factory()->create()->getKey()]);
        $this->on(EditPostTool::class, 'talk-message', $sticker, ['body' => 'x'])->assertHasErrors([self::NOT_EDITABLE]);
    }

    /** The post goes after the tool has read it and before the Action takes its lock. */
    #[DataProvider('swept')]
    public function test_a_post_deleted_meanwhile_answers_as_one_that_is_not_there(string $tool, string $type, string $refusal): void
    {
        $post = $this->make($type, $this->me);
        $class = $post::class;
        $class::retrieved(fn (Model $read) => DB::table($read->getTable())->where('id', $read->getKey())->delete());

        try {
            $this->on($tool, $type, $post, ['body' => 'x'])->assertHasErrors([$refusal]);
        } finally {
            Event::forget('eloquent.retrieved: '.$class);
        }
    }

    /** @return array<string, array{class-string, string, string}> */
    public static function swept(): array
    {
        return [
            'edited diary' => [EditPostTool::class, 'diary', self::NOT_EDITABLE],
            'edited topic' => [EditPostTool::class, 'topic', self::NOT_EDITABLE],
            'edited event' => [EditPostTool::class, 'event', self::NOT_EDITABLE],
            'topic commented on' => [PostCommentTool::class, 'topic', self::NOT_REACTABLE],
            'event commented on' => [PostCommentTool::class, 'event', self::NOT_REACTABLE],
        ];
    }

    public function test_a_member_who_left_the_group_edits_nothing_there(): void
    {
        $posts = ['topic' => $this->make('topic', $this->me), 'talk-message' => $this->make('talk-message', $this->me)];
        $this->group->members()->where('member_id', $this->me->getKey())->delete();

        foreach ($posts as $type => $post) {
            $this->on(EditPostTool::class, $type, $post, ['body' => 'x'])->assertHasErrors([self::NOT_EDITABLE]);
        }
    }
}
