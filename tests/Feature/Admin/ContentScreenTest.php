<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Content\ContentKind;
use App\Admin\Content\ContentScreen;
use App\Admin\Members\MemberListScreen;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DiaryCommentImage;
use App\Models\DiaryImage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventCommentImage;
use App\Models\GroupEventImage;
use App\Models\GroupEventMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\GroupTopicCommentImage;
use App\Models\GroupTopicImage;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Models\TimelinePostImage;
use App\Services\SnsSettingService;
use App\Support\BodyFormat;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ContentScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite()->actingAsAdmin();
    }

    /** @return array<string, array{ContentKind}> */
    public static function kinds(): array
    {
        return array_column(array_map(static fn (ContentKind $kind): array => [$kind->value, [$kind]], ContentKind::cases()), 1, 0);
    }

    #[DataProvider('kinds')]
    public function test_a_tab_lists_its_kind_and_nothing_else_with_queries_that_do_not_grow(ContentKind $kind): void
    {
        $made = $this->make($kind);
        foreach (ContentKind::cases() as $other) {
            $other === $kind || $this->make($other);
        }
        $rows = $this->rows($kind);
        $this->assertContains($made->getKey(), array_column($rows, 'id'));
        $this->assertSame($kind->query()->count(), count($rows));

        $count = $this->queriesOf(fn () => $this->rows($kind));
        for ($i = 0; $i < 3; $i++) {
            $this->make($kind);
        }
        $this->assertSame($count, $this->queriesOf(fn () => $this->rows($kind)));
    }

    #[DataProvider('kinds')]
    public function test_every_order_and_a_search_work_and_the_search_goes_through_the_helper(ContentKind $kind): void
    {
        $this->make($kind);
        $sortable = $this->props($kind)['sortable'];
        $this->assertSame([], array_diff($sortable, $this->props($kind)['columns']));
        foreach ($sortable as $column) {
            $this->assertNotEmpty($this->rows($kind, ['sort' => $column]));
            $this->assertNotEmpty($this->rows($kind, ['sort' => "-{$column}"]));
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->rows($kind, ['q' => 'x']);
        $searches = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => stripos($sql, ' like ') !== false);
        $this->assertNotEmpty($searches);
        foreach ($searches as $sql) {
            $this->assertStringContainsString('ESCAPE ?', $sql);
        }
    }

    #[DataProvider('kinds')]
    public function test_a_whole_number_finds_the_row_with_that_id(ContentKind $kind): void
    {
        $made = $this->make($kind, ['id' => 9100007]);
        $this->make($kind, ['id' => 91000070]);

        $this->assertSame([$made->getKey()], array_column($this->rows($kind, ['q' => '９１００００７']), 'id'));
        $this->assertSame([$made->getKey()], array_column($this->rows($kind, ['id' => '9100007']), 'id'));
    }

    public function test_a_search_reaches_the_body_the_writer_and_the_group_but_the_body_is_not_shown(): void
    {
        $writer = Member::factory()->create(['name' => 'Hanako']);
        $group = Group::factory()->create(['name' => 'Hikers']);
        $diary = Diary::factory()->create(['title' => 'Plain', 'body' => 'mentions Needle here', 'member_id' => $writer]);
        $topic = GroupTopic::factory()->create(['name' => 'Plain', 'body' => 'mentions Needle here', 'group_id' => $group]);
        $event = GroupEvent::factory()->create(['name' => 'Plain', 'body' => 'mentions Needle here', 'group_id' => $group]);

        foreach ([[ContentKind::Diaries, $diary, 'hanako needle'], [ContentKind::Topics, $topic, 'needle hikers'], [ContentKind::Events, $event, 'HIKERS needle']] as [$kind, $made, $search]) {
            $this->make($kind);
            $rows = $this->rows($kind, ['q' => $search]);
            $this->assertSame([$made->getKey()], array_column($rows, 'id'));
            $this->assertStringNotContainsString('Needle', json_encode($rows));
        }
    }

    /** @return array<string, array{ContentKind, class-string<Model>, string}> a picture of each kind, and its key to the post */
    public static function read(): array
    {
        return [
            'diary' => [ContentKind::Diaries, DiaryImage::class, 'diary_id'],
            'diary comment' => [ContentKind::DiaryComments, DiaryCommentImage::class, 'diary_comment_id'],
            'timeline post' => [ContentKind::Timeline, TimelinePostImage::class, 'timeline_post_id'],
            'timeline reply' => [ContentKind::TimelineReplies, TimelinePostImage::class, 'timeline_post_id'],
            'topic' => [ContentKind::Topics, GroupTopicImage::class, 'post_id'],
            'topic comment' => [ContentKind::TopicComments, GroupTopicCommentImage::class, 'post_id'],
            'event' => [ContentKind::Events, GroupEventImage::class, 'post_id'],
            'event comment' => [ContentKind::EventComments, GroupEventCommentImage::class, 'post_id'],
        ];
    }

    /** @param  class-string<Model>  $picture */
    #[DataProvider('read')]
    public function test_a_post_is_read_whole_with_its_pictures(ContentKind $kind, string $picture, string $key): void
    {
        $body = "First line\n\nhttps://example.com/x <b>as typed</b> ".str_repeat('long ', 15).'end';
        $record = $this->make($kind, ['body' => $body]);
        $image = $picture::factory()->create([$key => $record]);
        [$row] = $this->rows($kind);

        $this->getJson($row['readUrl'])->assertOk()
            ->assertHeader('Cache-Control', 'no-store, no-transform, private')
            ->assertJsonPath('body', $body)
            ->assertJsonPath('title', $record->title ?? $record->name)
            ->assertJsonPath('pictures', [route('admin.file.raw', ['file' => $image->file_id])]);
    }

    public function test_a_markdown_body_is_read_as_text_that_shows_where_its_links_lead(): void
    {
        $diary = Diary::factory()->create(['body' => '**Bold** [here](https://example.com/bait)', 'format' => BodyFormat::Markdown]);

        $this->getJson("/admin/posts/diaries/{$diary->id}")->assertOk()->assertJsonPath('body', 'Bold here (https://example.com/bait)');
    }

    public function test_what_was_written_beside_the_body_is_read_too(): void
    {
        $event = GroupEvent::factory()->create(['open_date' => '2026-08-14', 'open_time' => '19:30', 'open_date_comment' => 'after work', 'area' => 'The old mill']);
        $poll = Poll::query()->create(['pollable_type' => $event->getMorphClass(), 'pollable_id' => $event->id, 'question' => 'Which way?', 'is_multiple' => false, 'shows_names' => false]);
        $poll->options()->createMany([['number' => 1, 'label' => 'Train'], ['number' => 2, 'label' => 'Bus']]);

        $this->getJson("/admin/posts/events/{$event->id}")->assertOk()->assertJsonPath('details', [
            ['label' => 'Event Date', 'text' => '2026-08-14 19:30 (after work)'],
            ['label' => 'Area', 'text' => 'The old mill'],
            ['label' => 'Poll', 'text' => "Which way?\n- Train\n- Bus"],
        ]);
    }

    public function test_what_only_its_author_can_open_is_not_read(): void
    {
        $private = Diary::factory()->create(['title' => '', 'body' => 'Dear me', 'visibility' => Visibility::Private]);
        $comment = DiaryComment::factory()->create(['diary_id' => $private, 'body' => 'Note to self']);
        $friends = Diary::factory()->create(['visibility' => Visibility::Friends]);

        $rows = array_column($this->rows(ContentKind::Diaries), null, 'id');
        $this->assertNull($rows[$private->id]['readUrl']);
        $this->assertSame('Untitled', $rows[$private->id]['text']);
        $this->assertNotNull($rows[$friends->id]['readUrl']);
        [$row] = $this->rows(ContentKind::DiaryComments);
        $this->assertSame(['Comment', null], [$row['text'], $row['readUrl']]);
        GroupEventMember::factory()->create();
        $this->assertNull($this->rows(ContentKind::Participants)[0]['readUrl']);

        $this->getJson("/admin/posts/diaries/{$private->id}")->assertNotFound();
        $this->getJson("/admin/posts/diary-comments/{$comment->id}")->assertNotFound();
        $this->getJson('/admin/posts/participants/'.GroupEventMember::query()->value('id'))->assertNotFound();
        $this->getJson('/admin/posts/diaries/999999')->assertNotFound();
        $this->getJson("/admin/posts/diaries/{$friends->id}")->assertOk();
    }

    public function test_the_search_does_not_tell_what_is_in_a_diary_only_its_author_can_open(): void
    {
        $made = [];
        foreach ([Visibility::Private, Visibility::Friends] as $visibility) {
            $diary = Diary::factory()->create(['title' => 'Holiday', 'body' => 'the Needle', 'visibility' => $visibility]);
            $comment = DiaryComment::factory()->create(['diary_id' => $diary, 'body' => 'a Thread', 'member_id' => Member::factory()->create(['name' => 'Writer'.$visibility->name])]);
            $made[$visibility->value] = [$diary->id, $comment->id];
        }
        $found = fn (ContentKind $kind, string $q): array => collect($this->rows($kind, ['q' => $q]))->pluck('id')->sort()->values()->all();
        [[$hiddenDiary, $hiddenComment], [$diary, $comment]] = array_values($made);

        $this->assertSame([$diary], $found(ContentKind::Diaries, 'needle'));
        $this->assertSame([$diary], $found(ContentKind::Diaries, 'holiday needle'));
        $this->assertSame([$comment], $found(ContentKind::DiaryComments, 'needle'));
        $this->assertSame([$comment], $found(ContentKind::DiaryComments, 'thread'));

        // The title is in the list, and so is the writer.
        $this->assertSame([$hiddenDiary, $diary], $found(ContentKind::Diaries, 'holiday'));
        $this->assertSame([$hiddenComment, $comment], $found(ContentKind::DiaryComments, 'holiday'));
        $this->assertSame([$hiddenComment], $found(ContentKind::DiaryComments, 'WriterPrivate'));
    }

    public function test_a_timeline_post_closed_to_the_administrator_is_read_unless_it_is_its_authors_alone(): void
    {
        $friends = TimelinePost::factory()->friends()->create(['body' => 'friends Needle']);
        $private = TimelinePost::factory()->private()->create(['body' => 'private Needle']);
        $reply = TimelinePost::factory()->replyTo($friends)->create(['body' => 'a Thread']);
        $hidden = TimelinePost::factory()->replyTo($private)->create(['body' => 'a hidden Thread']);

        $rows = array_column($this->rows(ContentKind::Timeline), null, 'id');
        $this->assertSame(['friends Needle', 1, __('%Activity% post'), null], [$rows[$friends->id]['text'], $rows[$friends->id]['comments']['count'], $rows[$private->id]['text'], $rows[$private->id]['readUrl']]);
        $this->assertSame([$reply->id], array_column($this->rowsAt($rows[$friends->id]['comments']['url']), 'id'));
        [$row] = $this->rows(ContentKind::TimelineReplies);
        $this->assertSame([$hidden->id, __('%Activity% reply'), __('%Activity% post'), null], [$row['id'], $row['text'], $row['parent']['name'], $row['readUrl']]);

        $this->assertSame([$friends->id], array_column($this->rows(ContentKind::Timeline, ['q' => 'needle']), 'id'));
        foreach (['needle', 'thread'] as $word) {
            $this->assertSame([$reply->id], array_column($this->rows(ContentKind::TimelineReplies, ['q' => $word]), 'id'));
        }
        $this->assertSame([$private->id], array_column($this->rows(ContentKind::Timeline, ['visibility' => (string) Visibility::Private->value]), 'id'));

        $this->getJson("/admin/posts/timeline/{$friends->id}")->assertOk()->assertJsonPath('body', 'friends Needle');
        foreach (["timeline/{$private->id}", "timeline-replies/{$hidden->id}", "timeline/{$reply->id}", "timeline-replies/{$friends->id}"] as $closed) {
            $this->getJson("/admin/posts/{$closed}")->assertNotFound();
        }
        $this->remove(ContentKind::Timeline, $private, url('/admin/posts'))->assertSessionHas('status');
        $this->assertModelMissing($hidden);
    }

    public function test_a_member_without_the_role_reads_nothing_through_the_panel(): void
    {
        $diary = Diary::factory()->create();

        $this->actingAs($diary->member, 'member')->getJson("/admin/posts/diaries/{$diary->id}")->assertForbidden();
    }

    public function test_it_reaches_a_private_diary_and_filters_by_visibility(): void
    {
        $private = Diary::factory()->create(['visibility' => Visibility::Private]);
        Diary::factory()->create(['visibility' => Visibility::Members]);

        $rows = $this->rows(ContentKind::Diaries, ['visibility' => (string) Visibility::Private->value]);
        $this->assertSame([[$private->id, __(Visibility::Private->label())]], array_map(fn (array $row): array => [$row['id'], $row['visibility']], $rows));
        $this->assertCount(2, $this->rows(ContentKind::Diaries, ['visibility' => 'nonsense']));
    }

    public function test_a_timeline_post_stored_as_open_counts_as_one_for_all_members(): void
    {
        $open = TimelinePost::factory()->create(['visibility' => Visibility::Open]);
        TimelinePost::factory()->create(['visibility' => Visibility::Friends]);

        $rows = $this->rows(ContentKind::Timeline, ['visibility' => (string) Visibility::Members->value]);
        $this->assertSame([[$open->id, __(Visibility::Members->label())]], array_map(fn (array $row): array => [$row['id'], $row['visibility']], $rows));
    }

    public function test_a_post_leads_to_what_hangs_on_it_and_back(): void
    {
        $event = GroupEvent::factory()->create(['open_date' => '2026-08-14', 'created_at' => '2026-08-10 09:05:16']);
        $comments = GroupEventComment::factory()->count(2)->create(['group_event_id' => $event]);
        $participant = GroupEventMember::factory()->create(['group_event_id' => $event]);
        GroupEventComment::factory()->create();
        GroupEventMember::factory()->create();

        $row = array_column($this->rows(ContentKind::Events), null, 'id')[$event->id];
        $this->assertSame(['2026-08-14', '2026-08-10 09:05', $event->group->name], [$row['openDate'], $row['createdAt'], $row['group']]);
        $this->assertSame([2, 1], [$row['comments']['count'], $row['participants']['count']]);

        $this->assertEqualsCanonicalizing($comments->pluck('id')->all(), array_column($this->rowsAt($row['comments']['url']), 'id'));
        [$found] = $this->rowsAt($row['participants']['url']);
        $this->assertSame([$participant->id, ['name' => $participant->member->name, 'url' => MemberListScreen::urlFor($participant->member)]], [$found['id'], $found['member']]);
        $this->assertSame([$event->id], array_column($this->rowsAt($found['parent']['url']), 'id'));
    }

    public function test_what_one_member_wrote_is_looked_through_tab_by_tab(): void
    {
        $writer = Member::factory()->create();
        $diary = Diary::factory()->for($writer)->create();
        $comment = DiaryComment::factory()->for($writer)->create();
        $this->make(ContentKind::Diaries);

        $list = $this->propsAt('/admin/members?member='.$writer->id)['list']['rows'][0];
        $this->assertSame(route('member.profile.show', $writer), $list['profileUrl']);
        $props = $this->propsAt($list['postsUrl']);
        $this->assertSame([$diary->id], array_column($props['list']['rows'], 'id'));
        $this->assertSame(['1', '1', '0'], array_map(static fn (array $tab): string => (string) preg_replace('/.*\((\d+)\)$/', '$1', $tab['label']), array_slice($props['tabs'], 0, 3)));
        $this->assertSame([$comment->id], array_column($this->rowsAt($props['tabs'][1]['href']), 'id'));
    }

    public function test_it_says_what_is_deleted_elsewhere_while_the_site_has_it(): void
    {
        $this->assertStringContainsString('said in talk', $this->props(ContentKind::Diaries)['note']);
        app(SnsSettingService::class)->put(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->assertNull($this->props(ContentKind::Diaries)['note']);
    }

    public function test_participants_have_a_tab_only_while_shown(): void
    {
        $tabs = fn (ContentKind $kind): array => array_column($this->props($kind)['tabs'], 'active', 'label');

        $this->assertArrayNotHasKey('Event Participants', $tabs(ContentKind::Events));
        $this->assertTrue($tabs(ContentKind::Participants)['Event Participants']);
    }

    public function test_what_hangs_on_a_post_is_found_by_its_group_too(): void
    {
        $group = Group::factory()->create(['name' => 'Hikers']);
        $event = GroupEvent::factory()->create(['group_id' => $group]);
        $topic = GroupTopic::factory()->create(['group_id' => $group]);
        $made = [
            [ContentKind::TopicComments, GroupTopicComment::factory()->create(['group_topic_id' => $topic])],
            [ContentKind::EventComments, GroupEventComment::factory()->create(['group_event_id' => $event])],
            [ContentKind::Participants, GroupEventMember::factory()->create(['group_event_id' => $event])],
        ];

        foreach ($made as [$kind, $record]) {
            $this->make($kind);
            $this->assertSame([$record->getKey()], array_column($this->rows($kind, ['q' => 'hikers']), 'id'));
        }
    }

    public function test_a_name_is_short_and_never_blank(): void
    {
        $long = GroupTopic::factory()->create(['name' => str_repeat('あ', 5000)]);
        $blank = GroupTopic::factory()->create(['name' => '　']);
        GroupTopicComment::factory()->create(['group_topic_id' => $blank, 'body' => str_repeat("\n", 60).'At last']);

        $names = array_column($this->rows(ContentKind::Topics), 'text', 'id');
        $this->assertSame(60, mb_strlen($names[$long->id]));
        $this->assertSame('Untitled', $names[$blank->id]);
        [$comment] = $this->rows(ContentKind::TopicComments);
        $this->assertSame(['At last', 'Untitled'], [$comment['text'], $comment['parent']['name']]);
    }

    /** Its topic is deleted between the look at the comment and its own delete. */
    public function test_a_comment_whose_post_goes_meanwhile_is_said_to_be_gone(): void
    {
        $comment = GroupTopicComment::factory()->create();
        GroupTopicComment::retrieved(static fn (GroupTopicComment $read) => DB::table('group_topics')->where('id', $read->group_topic_id)->delete());

        $this->remove(ContentKind::TopicComments, $comment, ContentScreen::urlFor(ContentKind::TopicComments))->assertRedirect()->assertSessionHas('error');
    }

    public function test_a_withdrawn_writer_leaves_the_name_empty(): void
    {
        $topic = GroupTopic::factory()->create(['member_id' => null]);
        $comment = DiaryComment::factory()->create(['member_id' => null]);

        $this->assertNull(array_column($this->rows(ContentKind::Topics), 'member', 'id')[$topic->id]);
        $this->assertNull(array_column($this->rows(ContentKind::DiaryComments), 'member', 'id')[$comment->id]);
    }

    /** @return array<string, array{ContentKind, callable(): array{Model, list<Model>}}> what to delete, and what goes with it */
    public static function deletes(): array
    {
        $file = static fn (Model $image): Model => File::findOrFail($image->getAttribute('file_id'));

        return [
            'diary' => [ContentKind::Diaries, static function () use ($file): array {
                $diary = Diary::factory()->create();

                return [$diary, [DiaryComment::factory()->create(['diary_id' => $diary]), $file(DiaryImage::factory()->create(['diary_id' => $diary]))]];
            }],
            'diary comment' => [ContentKind::DiaryComments, static function () use ($file): array {
                $comment = DiaryComment::factory()->create();

                return [$comment, [$file(DiaryCommentImage::factory()->create(['diary_comment_id' => $comment]))]];
            }],
            'timeline post' => [ContentKind::Timeline, static function () use ($file): array {
                $post = TimelinePost::factory()->create();
                $reply = TimelinePost::factory()->replyTo($post)->create();

                return [$post, [$reply, $file(TimelinePostImage::factory()->create(['timeline_post_id' => $post])), $file(TimelinePostImage::factory()->create(['timeline_post_id' => $reply]))]];
            }],
            'timeline reply' => [ContentKind::TimelineReplies, static function () use ($file): array {
                $reply = TimelinePost::factory()->replyTo(TimelinePost::factory()->create())->create();

                return [$reply, [$file(TimelinePostImage::factory()->create(['timeline_post_id' => $reply]))]];
            }],
            'topic' => [ContentKind::Topics, static function () use ($file): array {
                $topic = GroupTopic::factory()->create();
                $comment = GroupTopicComment::factory()->create(['group_topic_id' => $topic]);

                return [$topic, [$comment, $file(GroupTopicImage::factory()->create(['post_id' => $topic])), $file(GroupTopicCommentImage::factory()->create(['post_id' => $comment]))]];
            }],
            'topic comment' => [ContentKind::TopicComments, static function () use ($file): array {
                $comment = GroupTopicComment::factory()->create();

                return [$comment, [$file(GroupTopicCommentImage::factory()->create(['post_id' => $comment]))]];
            }],
            'event' => [ContentKind::Events, static function () use ($file): array {
                $event = GroupEvent::factory()->create();
                $comment = GroupEventComment::factory()->create(['group_event_id' => $event]);

                return [$event, [$comment, $file(GroupEventImage::factory()->create(['post_id' => $event])), $file(GroupEventCommentImage::factory()->create(['post_id' => $comment]))]];
            }],
            'event comment' => [ContentKind::EventComments, static function () use ($file): array {
                $comment = GroupEventComment::factory()->create();

                return [$comment, [$file(GroupEventCommentImage::factory()->create(['post_id' => $comment]))]];
            }],
            'participant' => [ContentKind::Participants, static fn (): array => [GroupEventMember::factory()->create(), []]],
        ];
    }

    #[DataProvider('deletes')]
    public function test_a_delete_takes_what_hangs_on_it_and_its_pictures_and_is_recorded_once(ContentKind $kind, callable $make): void
    {
        [$record, $along] = $make();
        $from = ContentScreen::urlFor($kind, ['q' => 'a']);

        $this->remove($kind, $record, $from)->assertRedirect($from)->assertSessionHas('status');

        foreach ([$record, ...$along] as $gone) {
            $this->assertModelMissing($gone);
        }
        $this->remove($kind, $record, $from)->assertRedirect($from)->assertSessionHas('error');
        $this->assertDatabaseCount('admin_operations', 1);
    }

    public function test_a_member_without_the_role_deletes_nothing(): void
    {
        $diary = Diary::factory()->create();

        $this->actingAs($diary->member, 'member')->remove(ContentKind::Diaries, $diary, url('/'))->assertForbidden();
        $this->assertModelExists($diary);
    }

    public function test_the_old_addresses_lead_to_the_tabs(): void
    {
        foreach (['diaries' => 'diaries', 'diary-comments' => 'diary-comments', 'group-topics' => 'topics', 'group-topics/3' => 'topics', 'group-events/3' => 'events'] as $old => $kind) {
            $this->get("/admin/{$old}")->assertRedirect("/admin/posts?kind={$kind}");
        }
    }

    public function test_odd_values_in_the_address_break_nothing(): void
    {
        $this->make(ContentKind::Diaries);
        foreach (['kind=nonsense', 'kind[]=topics', 'kind=diaries&of=3', 'visibility[]=1', 'sort=text', 'page=0'] as $query) {
            $this->assertCount(1, $this->rowsAt('/admin/posts?'.$query), $query);
        }
        $this->assertSame([], $this->rowsAt('/admin/posts?kind=topic-comments&of=x'));
    }

    /** @param  array<string, mixed>  $attributes */
    private function make(ContentKind $kind, array $attributes = []): Model
    {
        $factory = $kind->model()::factory();

        return ($kind === ContentKind::TimelineReplies ? $factory->replyTo(TimelinePost::factory()->create()) : $factory)->create($attributes);
    }

    private function remove(ContentKind $kind, Model $record, string $from): TestResponse
    {
        session()->forget(['status', 'error']);

        return $this->from($from)->delete("/admin/posts/{$kind->value}/{$record->getKey()}");
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function props(ContentKind $kind, array $query = []): array
    {
        return $this->propsAt(ContentScreen::urlFor($kind, $query));
    }

    /**
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function rows(ContentKind $kind, array $query = []): array
    {
        return $this->props($kind, $query)['list']['rows'];
    }

    /** @return list<array<string, mixed>> */
    private function rowsAt(string $url): array
    {
        return $this->propsAt($url)['list']['rows'];
    }

    /** @return array<string, mixed> */
    private function propsAt(string $url): array
    {
        $props = [];
        $this->get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    private function queriesOf(callable $run): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $run();

        return count(DB::getQueryLog());
    }
}
