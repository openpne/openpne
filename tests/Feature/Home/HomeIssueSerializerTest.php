<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Features\GroupTalk\Queries\TalkSampleDigest;
use App\Features\Home\Data\HomeIssueDay;
use App\Features\Home\Data\HomeIssueMonth;
use App\Features\Home\HomeIssueSection;
use App\Features\Home\Queries\ShowHomeIssue;
use App\Features\Home\Queries\SummarizeHomeIssues;
use App\Features\Home\Serializers\HomeIssueSerializer;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DiaryImage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\HomeIssue;
use App\Models\HomeIssueItem;
use App\Models\Member;
use App\Models\MemberImage;
use App\Models\TimelinePost;
use App\Support\BodyFormat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Its subject is the shape: how much survived decides which keys are there. */
class HomeIssueSerializerTest extends TestCase
{
    use RefreshDatabase;

    /** A 06:00 publication, which dates its issue to the day that just ended (HomeIssueDay). */
    private const NOW = '2026-08-28 06:00:00';

    private Member $viewer;

    private HomeIssue $issue;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(self::NOW);

        $this->viewer = Member::factory()->create();
        $this->issue = HomeIssue::factory()->create([
            'number' => 7,
            'issue_date' => $this->now()->subDay()->toDateString(),
            'window_start' => $this->now()->subDay(),
            'published_at' => $this->now(),
        ]);
    }

    // --- what a story is, on a front page ---

    public function test_an_untitled_diary_is_headlined_by_its_opening_and_has_no_dek(): void
    {
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create(['title' => '', 'body' => "Soup\nand bread"]));

        $story = $this->page()['issue']['stories'][0];

        $this->assertSame(['Soup and bread', ''], [$story['headline'], $story['dek']]);
    }

    public function test_a_story_is_a_headline_a_dek_and_a_picture(): void
    {
        $diary = Diary::factory()->create([
            'title' => 'Morning walk',
            'format' => BodyFormat::Markdown,
            'body' => "**bold**\n\nand more",
        ]);
        DiaryImage::factory()->create(['diary_id' => $diary->getKey(), 'file_id' => File::factory(), 'number' => 1]);
        $this->feature(HomeIssueSection::Stories, $diary);

        $story = $this->page()['issue']['stories'][0];

        $this->assertSame('diary', $story['kind']);
        $this->assertSame("/diary/{$diary->getKey()}", $story['href']);
        $this->assertSame('Morning walk', $story['headline']);
        // Plain text: the block prints the dek as words, so no markup travels for it to render.
        $this->assertSame('bold and more', $story['dek']);
        $this->assertNotNull($story['image']);

        // The page draws no body, so nothing that only a drawn body could use rides along with it.
        foreach (['body', 'bodyHtml', 'format', 'linkCard', 'mentions', 'tags', 'images', 'excerpt'] as $key) {
            $this->assertArrayNotHasKey($key, $story, "`{$key}` is still shipped to a page that cannot draw it");
        }
    }

    /** Every rank in the same shape: the page ranks by the room it gives, not by what it is handed. */
    public function test_every_rank_arrives_in_the_same_shape_in_rank_order(): void
    {
        $ranked = [];

        foreach (range(1, 4) as $rank) {
            $ranked[] = $diary = Diary::factory()->create(['title' => "Story {$rank}"]);
            $this->feature(HomeIssueSection::Stories, $diary, rank: $rank);
        }

        $stories = $this->page()['issue']['stories'];

        $this->assertSame(
            array_map(fn (Diary $diary): int => $diary->getKey(), $ranked),
            array_column($stories, 'id'),
        );

        foreach ($stories as $story) {
            $this->assertSame(
                ['kind', 'id', 'href', 'headline', 'dek', 'author', 'group', 'createdAt', 'commentCount', 'image'],
                array_keys($story),
            );
        }
    }

    /** A dek is a line or three of a card, not a body: it is cut server-side and arrives already cut. */
    public function test_a_dek_is_cut_to_the_width_a_card_reads_at(): void
    {
        $diary = Diary::factory()->create(['body' => str_repeat('word ', 200)]);
        $this->feature(HomeIssueSection::Stories, $diary);

        $dek = $this->page()['issue']['stories'][0]['dek'];

        $this->assertSame(180, mb_strwidth($dek));
        $this->assertStringStartsWith($dek, $diary->body);
    }

    public function test_a_story_with_no_picture_says_so_rather_than_shipping_an_empty_one(): void
    {
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create());

        $this->assertNull($this->page()['issue']['stories'][0]['image']);
    }

    /** One picture, and it is the first the author posted — the shape every grid picture travels in. */
    public function test_a_storys_picture_is_the_first_of_them(): void
    {
        $diary = Diary::factory()->create();
        $first = File::factory()->create(['type' => 'image/png']);
        $second = File::factory()->create(['type' => 'image/png']);
        DiaryImage::factory()->create(['diary_id' => $diary->getKey(), 'file_id' => $second->getKey(), 'number' => 2]);
        DiaryImage::factory()->create(['diary_id' => $diary->getKey(), 'file_id' => $first->getKey(), 'number' => 1]);
        $this->feature(HomeIssueSection::Stories, $diary);

        $image = $this->page()['issue']['stories'][0]['image'];

        $this->assertSame($first->url(), $image['url']);
        $this->assertSame(
            ['id', 'url', 'thumbnailUrl', 'fitSources', 'cropSources', 'width', 'height', 'animatedSources'],
            array_keys($image),
        );
    }

    /**
     * The FK cascades a join row away with its file, so an unsaved row in the slot before a real one
     * is how the guard gets exercised.
     */
    public function test_a_picture_whose_file_is_gone_is_skipped_for_the_next_one(): void
    {
        $diary = Diary::factory()->create();
        $file = File::factory()->create(['type' => 'image/png']);
        DiaryImage::factory()->create(['diary_id' => $diary->getKey(), 'file_id' => $file->getKey(), 'number' => 2]);
        $this->feature(HomeIssueSection::Stories, $diary);

        $issue = $this->issue->fresh();
        $hydrated = app(ShowHomeIssue::class)($this->viewer, $issue);
        /** @var Diary $source */
        $source = $hydrated->items(HomeIssueSection::Stories)[0]->source;
        $source->setRelation('images', collect([new DiaryImage, ...$source->images->all()]));

        $story = HomeIssueSerializer::page($issue, $hydrated, null, null, $this->now())['issue']['stories'][0];

        $this->assertSame($file->url(), $story['image']['url']);

        // And with nothing behind it to draw, no picture at all rather than an empty one.
        $source->setRelation('images', collect([new DiaryImage]));

        $story = HomeIssueSerializer::page($issue, $hydrated, null, null, $this->now())['issue']['stories'][0];

        $this->assertNull($story['image']);
    }

    /**
     * The band is what survived, not what was published: an issue of four that lost three is an
     * issue of one.
     */
    public function test_the_band_follows_the_survivors_not_the_ledger(): void
    {
        $kept = Diary::factory()->create();
        $this->feature(HomeIssueSection::Stories, $kept, rank: 1);

        $gone = [];
        foreach (range(2, 4) as $rank) {
            $gone[] = $diary = Diary::factory()->create();
            $this->feature(HomeIssueSection::Stories, $diary, rank: $rank);
        }

        foreach ($gone as $diary) {
            $diary->delete();
        }

        $issue = $this->page()['issue'];

        $this->assertCount(1, $issue['stories']);
        $this->assertSame($kept->getKey(), $issue['stories'][0]['id']);
    }

    // --- which days it is about ---

    /**
     * A day of happenings runs 06:00 to 06:00, so the band names days and the colophon the stretch
     * they were drawn from: the URL day is the last of them.
     */
    public function test_an_issue_names_the_days_it_covers_and_the_stretch_behind_them(): void
    {
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create());

        $issue = $this->page()['issue'];

        $this->assertSame('2026-08-27', $issue['date']);
        $this->assertSame(['from' => '2026-08-27', 'to' => '2026-08-27'], $issue['bornDays']);
        $this->assertSame(
            [$this->now()->subDay()->toIso8601String(), $this->now()->toIso8601String()],
            [$issue['window']['from'], $issue['window']['to']],
        );
    }

    /** `number` is pinned only to stay off the one setUp already took. */
    public function test_a_factory_issue_is_dated_by_the_last_day_it_covers(): void
    {
        $this->issue = HomeIssue::factory()->create(['number' => 99]);
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create());

        $issue = $this->page()['issue'];

        $this->assertSame(
            HomeIssueDay::of(CarbonImmutable::parse($issue['window']['to'])->subSecond())->format('Y-m-d'),
            $issue['date'],
        );
    }

    /** A week behind one issue that only its last day filled is an issue about that day. */
    public function test_quiet_days_in_a_long_stretch_do_not_widen_the_band(): void
    {
        $this->issue->update(['window_start' => $this->now()->subDays(7)]);
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create());

        $issue = $this->page()['issue'];

        $this->assertSame(['from' => '2026-08-27', 'to' => '2026-08-27'], $issue['bornDays']);
        $this->assertSame('2026-08-27', $issue['date']);
    }

    /** Every section with a birth counts, and a talk burst by the messages it shows. */
    public function test_the_band_spans_the_births_of_everything_shown(): void
    {
        $this->issue->update(['window_start' => $this->now()->subDays(7)]);
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create(['created_at' => '2026-08-25 12:00:00']));
        $this->feature(HomeIssueSection::Newcomers, Member::factory()->create(['created_at' => '2026-08-26 12:00:00']));
        $this->feature(HomeIssueSection::NewGroups, Group::factory()->create(['created_at' => '2026-08-26 13:00:00']));

        $this->featureTalkSaidAt('2026-08-23 09:00:00');

        $this->assertSame(['from' => '2026-08-23', 'to' => '2026-08-26'], $this->page()['issue']['bornDays']);
    }

    /** @return array<string, array{HomeIssueSection}> */
    public static function sectionsWithABirth(): array
    {
        return [
            'stories' => [HomeIssueSection::Stories],
            'newcomers' => [HomeIssueSection::Newcomers],
            'new groups' => [HomeIssueSection::NewGroups],
            'talk' => [HomeIssueSection::Talk],
        ];
    }

    /** Alone in the issue, so a section whose births went unread would fall back to the window's days. */
    #[DataProvider('sectionsWithABirth')]
    public function test_each_section_dates_the_band_on_its_own(HomeIssueSection $section): void
    {
        $this->issue->update(['window_start' => $this->now()->subDays(7)]);
        $born = ['created_at' => '2026-08-24 12:00:00'];
        match ($section) {
            HomeIssueSection::Stories => $this->feature($section, Diary::factory()->create($born)),
            HomeIssueSection::Newcomers => $this->feature($section, Member::factory()->create($born)),
            HomeIssueSection::NewGroups => $this->feature($section, Group::factory()->create($born)),
            HomeIssueSection::Talk => $this->featureTalkSaidAt($born['created_at']),
        };

        $this->assertSame(['from' => '2026-08-24', 'to' => '2026-08-24'], $this->page()['issue']['bornDays']);
    }

    /** A block rather than a deletion, so the story is loaded and only the per-reader gate drops it. */
    public function test_a_story_the_reader_cannot_see_does_not_widen_the_band(): void
    {
        $this->issue->update(['window_start' => $this->now()->subDays(7)]);
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create(), rank: 1);
        $withheld = Diary::factory()->create(['created_at' => '2026-08-22 12:00:00']);
        $this->feature(HomeIssueSection::Stories, $withheld, rank: 2);
        $withheld->member->blocksMade()->attach($this->viewer, ['created_at' => now()]);

        $this->assertSame(['from' => '2026-08-27', 'to' => '2026-08-27'], $this->page()['issue']['bornDays']);

        $this->viewer = Member::factory()->create();
        $this->assertSame(['from' => '2026-08-22', 'to' => '2026-08-27'], $this->page()['issue']['bornDays']);
    }

    /**
     * The window is `(start, end]`, so a row born exactly on 06:00 closes the day before it — on
     * both ends of the stretch.
     */
    public function test_a_row_born_on_the_06_00_boundary_belongs_to_the_day_it_closes(): void
    {
        $this->issue->update(['window_start' => $this->now()->subDays(2)]);
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create(['created_at' => '2026-08-27 06:00:00']), rank: 1);
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create(['created_at' => self::NOW]), rank: 2);

        $this->assertSame(['from' => '2026-08-26', 'to' => '2026-08-27'], $this->page()['issue']['bornDays']);
    }

    /** The band never names a day outside the issue's own, whatever the ledger points at — on either side. */
    public function test_a_birth_outside_the_window_is_held_to_its_days(): void
    {
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create(['created_at' => '2026-08-01 12:00:00']));
        $this->featureTalkSaidAt('2026-08-28 09:00:00', until: $this->now()->addDay());

        $this->assertSame(['from' => '2026-08-27', 'to' => '2026-08-27'], $this->page()['issue']['bornDays']);
    }

    /** Nothing left to date the band by leaves it naming the window's own days. */
    public function test_with_nothing_surviving_the_band_falls_back_to_the_window(): void
    {
        $this->issue->update(['window_start' => $this->now()->subDays(7)]);
        $gone = Diary::factory()->create();
        $this->feature(HomeIssueSection::Stories, $gone);
        $gone->delete();

        $this->assertSame(['from' => '2026-08-21', 'to' => '2026-08-27'], $this->page()['issue']['bornDays']);
    }

    // --- what a story carries that its record does not ---

    /**
     * A post has no title, so the line it opens with is the headline and the dek is what is left —
     * printing the opening line twice is what a naive excerpt would do.
     */
    public function test_a_post_is_headlined_by_the_line_it_opens_with(): void
    {
        $post = TimelinePost::factory()->create(['body' => "the headline\nthe rest\nand more"]);
        $single = TimelinePost::factory()->create(['body' => 'one line only']);
        $this->feature(HomeIssueSection::Stories, $post, rank: 1);
        $this->feature(HomeIssueSection::Stories, $single, rank: 2);

        $stories = $this->page()['issue']['stories'];

        $this->assertSame(['the headline', 'the rest and more'], [$stories[0]['headline'], $stories[0]['dek']]);
        $this->assertSame(['one line only', ''], [$stories[1]['headline'], $stories[1]['dek']]);
    }

    /**
     * The block is one link named by its headline, so a post with no opening line to be called by
     * hands the words themselves over rather than leaving the link with no name at all.
     */
    public function test_a_post_that_opens_on_a_blank_line_is_headlined_by_its_words(): void
    {
        $this->feature(HomeIssueSection::Stories, TimelinePost::factory()->create(['body' => "\nwhat it says"]));

        $story = $this->page()['issue']['stories'][0];

        $this->assertSame(['what it says', ''], [$story['headline'], $story['dek']]);
    }

    public function test_a_board_story_names_the_group_it_was_posted_in(): void
    {
        $group = Group::factory()->create();
        $topic = GroupTopic::factory()->create([
            'group_id' => $group->getKey(),
            'name' => 'What the topic is called',
            'body' => 'what the topic says',
        ]);
        GroupTopicComment::factory()->count(3)->create(['group_topic_id' => $topic->getKey()]);
        $this->feature(HomeIssueSection::Stories, $topic);

        $story = $this->page()['issue']['stories'][0];

        $this->assertSame(['id' => $group->getKey(), 'name' => $group->name, 'imageUrl' => null, 'color' => null], $story['group']);
        $this->assertSame('What the topic is called', $story['headline']);
        $this->assertSame('what the topic says', $story['dek']);
        $this->assertSame(3, $story['commentCount']);
        $this->assertSame("/topics/{$topic->getKey()}", $story['href']);
    }

    /**
     * A withdrawn author is a byline the page has lost, not a story it drops: the board keeps the
     * record, and the front page prints it with nobody's name on it.
     */
    public function test_a_story_whose_author_has_withdrawn_carries_no_byline(): void
    {
        $group = Group::factory()->create();
        $topic = GroupTopic::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => null,
            'name' => 'Left behind',
        ]);
        $this->feature(HomeIssueSection::Stories, $topic);

        $story = $this->page()['issue']['stories'][0];

        $this->assertNull($story['author']);
        $this->assertSame('Left behind', $story['headline']);
        $this->assertSame($group->name, $story['group']['name']);
    }

    /** What a count counts is what can be read under the story: a post's replies, a diary's comments. */
    public function test_a_storys_count_is_what_was_said_under_it(): void
    {
        $post = TimelinePost::factory()->create();
        TimelinePost::factory()->count(3)->replyTo($post)->create();
        $diary = Diary::factory()->create();
        DiaryComment::factory()->count(2)->create(['diary_id' => $diary->getKey()]);

        $this->feature(HomeIssueSection::Stories, $post, rank: 1);
        $this->feature(HomeIssueSection::Stories, $diary, rank: 2);

        $stories = $this->page()['issue']['stories'];

        $this->assertSame([$post->getKey(), $diary->getKey()], array_column($stories, 'id'));
        $this->assertSame([3, 2], array_column($stories, 'commentCount'));
    }

    public function test_an_event_story_reads_like_every_other_one(): void
    {
        $event = GroupEvent::factory()->create(['name' => 'The gathering', 'body' => 'what the event says']);
        $this->feature(HomeIssueSection::Stories, $event);

        $story = $this->page()['issue']['stories'][0];

        $this->assertSame('event', $story['kind']);
        $this->assertSame('The gathering', $story['headline']);
        $this->assertSame("/events/{$event->getKey()}", $story['href']);
        $this->assertSame(0, $story['commentCount']);
        $this->assertSame($event->group->getKey(), $story['group']['id']);
    }

    /** A diary and a post have no group to name, and say so rather than leaving the key out. */
    public function test_a_story_with_no_group_carries_a_null_one(): void
    {
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create());

        $this->assertNull($this->page()['issue']['stories'][0]['group']);
    }

    // --- where everything points ---

    public function test_each_band_names_where_it_is_read(): void
    {
        $newcomer = Member::factory()->create();
        $newGroup = Group::factory()->create();
        $talking = Group::factory()->create();
        $said = GroupMessage::factory()->create([
            'group_id' => $talking->getKey(),
            'created_at' => $this->now()->subHours(2),
            'updated_at' => $this->now()->subHours(2),
        ]);

        $this->feature(HomeIssueSection::Newcomers, $newcomer);
        $this->feature(HomeIssueSection::NewGroups, $newGroup);
        $this->feature(HomeIssueSection::Talk, $talking, stats: [
            'since' => $this->now()->subDay()->toIso8601String(),
            'until' => $this->now()->toIso8601String(),
        ]);

        $issue = $this->page()['issue'];

        $this->assertSame('/home/2026/08/27', $issue['href']);
        $this->assertSame("/member/{$newcomer->getKey()}", $issue['newcomers'][0]['href']);
        $this->assertSame("/groups/{$newGroup->getKey()}", $issue['newGroups'][0]['href']);
        // The way into a burst is the message it starts on, not the foot of the room.
        $this->assertSame("/groups/{$talking->getKey()}/talk?m={$said->getKey()}", $issue['talkBursts'][0]['href']);
        $this->assertSame($talking->getKey(), $issue['talkBursts'][0]['group']['id']);
        $this->assertSame(1, $issue['talkBursts'][0]['count']);
    }

    /**
     * A burst is a conversation to read: the last turns of the stretch, oldest first, each in the
     * shape the room's own stream ships them in — with the pictures the reader may have.
     */
    public function test_a_burst_carries_the_end_of_the_conversation(): void
    {
        $group = Group::factory()->create();
        $author = Member::factory()->create();

        $said = array_map(function (int $minute) use ($group, $author): GroupMessage {
            $at = $this->now()->subHours(3)->addMinutes($minute);

            return GroupMessage::factory()->create([
                'group_id' => $group->getKey(),
                'member_id' => $author->getKey(),
                'body' => "turn {$minute}",
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }, range(1, TalkSampleDigest::EXCERPT + 2));

        $picture = File::factory()->create([
            'type' => 'image/png',
            'related_entity_type' => 'groupMessage',
            'related_entity_id' => $said[2]->getKey(),
        ]);
        GroupMessageImage::query()->create([
            'group_message_id' => $said[2]->getKey(),
            'file_id' => $picture->getKey(),
            'number' => 1,
        ]);

        $this->feature(HomeIssueSection::Talk, $group, stats: [
            'since' => $this->now()->subDay()->toIso8601String(),
            'until' => $this->now()->toIso8601String(),
        ]);

        $burst = $this->page()['issue']['talkBursts'][0];

        // How much was said is the whole stretch; what is printed is the end of it.
        $this->assertSame(TalkSampleDigest::EXCERPT + 2, $burst['count']);
        $this->assertSame(
            array_map(fn (GroupMessage $message): int => $message->getKey(), array_slice($said, 2)),
            array_column($burst['messages'], 'id'),
        );

        $this->assertSame(
            ['id', 'author', 'body', 'mentions', 'createdAt', 'images'],
            array_keys($burst['messages'][0]),
        );
        $this->assertSame($author->getKey(), $burst['messages'][0]['author']['id']);
        $this->assertSame('turn 3', $burst['messages'][0]['body']);
        $this->assertSame([$picture->url()], array_column($burst['messages'][0]['images'], 'url'));

        // The faces and the pictures are the excerpt's; nothing is reported twice beside it.
        $this->assertSame(['group', 'count', 'messages', 'href'], array_keys($burst));
    }

    /** The faces grid's shape is a contract between the pages that draw it, not a detail of one. */
    public function test_a_newcomer_arrives_in_the_shape_every_faces_grid_reads(): void
    {
        $this->feature(HomeIssueSection::Newcomers, Member::factory()->create());

        $this->assertSame(
            ['id', 'name', 'imageUrl', 'avatarColor', 'isAi', 'href'],
            array_keys($this->page()['issue']['newcomers'][0]),
        );
    }

    public function test_a_calendar_row_carries_the_day_it_falls_on(): void
    {
        $event = GroupEvent::factory()->create(['open_date' => $this->now()->addDays(3), 'open_time' => '18:30']);
        $this->feature(HomeIssueSection::UpcomingEvents, $event);

        $row = $this->page()['issue']['upcomingEvents'][0];

        $this->assertSame($this->now()->addDays(3)->format('Y-m-d'), $row['openDate']);
        $this->assertSame('18:30', $row['openTime']);
        $this->assertSame('event', $row['kind']);
    }

    /** A row moved to another day or time after publishing would otherwise stand out of order. */
    public function test_the_calendar_is_in_the_order_the_events_have_now(): void
    {
        $day = $this->now()->startOfDay()->addDays(3);
        $published = [
            'evening' => ['open_date' => $day, 'open_time' => '18:30'],
            'tomorrow' => ['open_date' => $day->addDay(), 'open_time' => '07:00'],
            'untimed' => ['open_date' => $day, 'open_time' => null],
            'morning' => ['open_date' => $day, 'open_time' => '09:00'],
            'second morning' => ['open_date' => $day, 'open_time' => '09:00'],
        ];
        $rank = 0;
        foreach ($published as $name => $when) {
            $this->feature(HomeIssueSection::UpcomingEvents, GroupEvent::factory()->create(['name' => $name, ...$when]), ++$rank);
        }

        $this->assertSame(
            ['untimed', 'morning', 'second morning', 'evening', 'tomorrow'],
            array_column($this->page()['issue']['upcomingEvents'], 'name'),
        );
    }

    // --- the colophon and the pager ---

    /**
     * "Current" is whether the page is showing what there is, not whether it is dated today: a fresh
     * front page covers the day before.
     */
    public function test_an_issue_says_whether_it_is_the_freshest_there_could_be(): void
    {
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create());

        $this->assertTrue($this->page()['issue']['isCurrent']);

        // A day was missed: the 27th's issue is no longer the last one that could have come out.
        $this->issue->update(['issue_date' => $this->now()->subDays(2)->toDateString()]);

        $this->assertFalse($this->page()['issue']['isCurrent']);
    }

    public function test_the_pager_names_the_issues_either_side(): void
    {
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create());

        $previous = HomeIssue::factory()->create([
            'number' => 6,
            'issue_date' => $this->now()->subDays(2)->toDateString(),
            'window_start' => $this->now()->subDays(2),
            'published_at' => $this->now()->subDay(),
        ]);

        $page = $this->page(previous: $previous);

        $this->assertSame(
            ['date' => '2026-08-26', 'number' => 6, 'href' => '/home/2026/08/26'],
            $page['prev'],
        );
        $this->assertNull($page['next']);
    }

    public function test_a_day_with_no_issue_is_a_null_issue_with_the_pager_intact(): void
    {
        $page = HomeIssueSerializer::page(null, null, null, null, $this->now());

        $this->assertNull($page['issue']);
        $this->assertNull($page['prev']);
        $this->assertNull($page['next']);
    }

    // --- what an empty section looks like ---

    public function test_an_empty_section_is_a_missing_key_and_never_an_empty_list(): void
    {
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create());

        $issue = $this->page()['issue'];

        foreach (['talkBursts', 'newcomers', 'newGroups', 'upcomingEvents'] as $key) {
            $this->assertFalse(array_key_exists($key, $issue), "`{$key}` was shipped as an empty section");
        }
    }

    // --- a month of issues ---

    public function test_a_day_is_its_date_and_what_it_shows(): void
    {
        $diary = Diary::factory()->create(['title' => 'Morning walk']);
        DiaryImage::factory()->create(['diary_id' => $diary->getKey(), 'file_id' => File::factory(), 'number' => 1]);
        DiaryComment::factory()->count(2)->create(['diary_id' => $diary->getKey()]);
        $this->feature(HomeIssueSection::Stories, $diary);

        $day = $this->month()['days'][0];

        $this->assertSame(
            ['date', 'number', 'href', 'bornDays', 'items', 'more', 'newcomers', 'newGroups'],
            array_keys($day),
        );
        $this->assertSame('2026-08-27', $day['date']);
        $this->assertSame('/home/2026/08/27', $day['href']);
        $this->assertSame(['from' => '2026-08-27', 'to' => '2026-08-27'], $day['bornDays']);
        $this->assertSame(0, $day['more']);
        $this->assertSame([], $day['newcomers']);
        $this->assertSame([], $day['newGroups']);

        [$item] = $day['items'];

        $this->assertSame(['kind', 'href', 'headline', 'responses', 'groupName'], array_keys($item));
        $this->assertSame('diary', $item['kind']);
        $this->assertSame("/diary/{$diary->getKey()}", $item['href']);
        $this->assertSame('Morning walk', $item['headline']);
        $this->assertSame(2, $item['responses']);
        $this->assertNull($item['groupName']);
    }

    public function test_each_kind_of_story_is_opened_where_it_is_read(): void
    {
        $post = TimelinePost::factory()->create(['body' => "First line\nand the rest"]);
        TimelinePost::factory()->count(2)->replyTo($post)->create();
        $topic = GroupTopic::factory()->create(['name' => 'What the topic is called']);
        $event = GroupEvent::factory()->create(['name' => 'The gathering']);

        $this->feature(HomeIssueSection::Stories, $post, rank: 1);
        $this->feature(HomeIssueSection::Stories, $topic, rank: 2);
        $this->feature(HomeIssueSection::Stories, $event, rank: 3);

        $items = $this->month()['days'][0]['items'];

        $this->assertSame(
            ["/timeline/{$post->getKey()}", "/topics/{$topic->getKey()}", "/events/{$event->getKey()}"],
            array_column($items, 'href'),
        );
        $this->assertSame(['timeline', 'topic', 'event'], array_column($items, 'kind'));
        $this->assertSame([null, $topic->group->name, $event->group->name], array_column($items, 'groupName'));
        $this->assertSame(['First line', 'What the topic is called', 'The gathering'], array_column($items, 'headline'));
        $this->assertSame([2, 0, 0], array_column($items, 'responses'));
    }

    public function test_a_room_is_shown_by_what_was_last_said_in_it(): void
    {
        $group = Group::factory()->create();
        $speaker = Member::factory()->create();
        $this->say($group, ['body' => 'said before']);
        $last = $this->say($group, ['member_id' => $speaker->getKey(), 'body' => "said last\nover two lines"], minutes: 1);
        $this->talk($group);

        [$item] = $this->month()['days'][0]['items'];

        $this->assertSame(
            [
                'kind' => 'talk',
                'href' => "/groups/{$group->getKey()}/talk?m={$last->getKey()}",
                'group' => ['id' => $group->getKey(), 'name' => $group->name, 'imageUrl' => null, 'color' => null],
                'speaker' => [
                    'id' => $speaker->getKey(),
                    'name' => $speaker->name,
                    'imageUrl' => null,
                    'avatarColor' => $speaker->avatar_color?->hex(),
                    'isAi' => false,
                ],
                'line' => 'said last over two lines',
                'count' => 2,
                'image' => null,
            ],
            $item,
        );
    }

    public function test_a_room_that_ended_on_a_picture_shows_the_picture(): void
    {
        $group = Group::factory()->create();
        $file = $this->attach($this->say($group, ['body' => '']));
        $this->talk($group);

        [$item] = $this->month()['days'][0]['items'];

        $this->assertSame(__('Image'), $item['line']);
        $this->assertSame($file->url(), $item['image']['url']);
        $this->assertSame(
            ['id', 'url', 'thumbnailUrl', 'fitSources', 'cropSources', 'width', 'height', 'animatedSources'],
            array_keys($item['image']),
        );
    }

    /** The row says a picture is there and the gate says the reader may not have it: the gate is heard. */
    public function test_a_refused_picture_leaves_neither_a_picture_nor_a_word_for_one(): void
    {
        $group = Group::factory()->create();
        $refused = $this->attach($this->say($group, ['body' => '']));
        $this->talk($group);

        Gate::before(function (?Member $user, string $ability, array $arguments) use ($refused): ?bool {
            $subject = $arguments[0] ?? null;

            return $ability === 'view' && $subject instanceof File && $subject->is($refused) ? false : null;
        });

        [$item] = $this->month()['days'][0]['items'];

        $this->assertSame('', $item['line']);
        $this->assertNull($item['image']);
        $this->assertSame($group->getKey(), $item['group']['id']);
        $this->assertSame(1, $item['count']);
    }

    public function test_a_withdrawn_speaker_is_nobody_and_the_line_is_kept(): void
    {
        $group = Group::factory()->create();
        GroupMessage::factory()->withdrawnAuthor()->create([
            'group_id' => $group->getKey(),
            'body' => 'left behind',
            'created_at' => $this->now()->subHours(2),
            'updated_at' => $this->now()->subHours(2),
        ]);
        $this->talk($group);

        [$item] = $this->month()['days'][0]['items'];

        $this->assertNull($item['speaker']);
        $this->assertSame('left behind', $item['line']);
    }

    public function test_a_day_says_how_many_more_it_holds_than_it_shows(): void
    {
        foreach (range(1, 4) as $rank) {
            $this->feature(HomeIssueSection::Stories, Diary::factory()->create(), rank: $rank);
        }

        $group = Group::factory()->create();
        $this->say($group);
        $this->talk($group);

        $day = $this->month()['days'][0];

        $this->assertSame(['diary', 'talk', 'diary'], array_column($day['items'], 'kind'));
        $this->assertSame(2, $day['more']);
    }

    public function test_the_names_of_a_day_are_faces_names_and_where_they_lead(): void
    {
        $newcomer = Member::factory()->create();
        MemberImage::factory()->create(['member_id' => $newcomer->getKey()]);
        $newGroup = Group::factory()->create(['file_id' => File::factory()]);
        $this->feature(HomeIssueSection::Newcomers, $newcomer);
        $this->feature(HomeIssueSection::NewGroups, $newGroup);

        $day = $this->month()['days'][0];

        $this->assertSame(
            [[
                'id' => $newcomer->getKey(),
                'name' => $newcomer->name,
                'imageUrl' => $newcomer->load('avatar.file')->avatar->file->thumbnailUrl(120, 120, square: true),
                'avatarColor' => $newcomer->avatar_color?->hex(),
                'isAi' => false,
                'href' => "/member/{$newcomer->getKey()}",
            ]],
            $day['newcomers'],
        );
        $this->assertSame(
            [[
                'id' => $newGroup->getKey(),
                'name' => $newGroup->name,
                'imageUrl' => $newGroup->load('image')->image->thumbnailUrl(120, 120, square: true),
                'color' => null,
                'href' => "/groups/{$newGroup->getKey()}",
            ]],
            $day['newGroups'],
        );
        // Names are not what a day counts as more.
        $this->assertSame([], $day['items']);
        $this->assertSame(0, $day['more']);
    }

    public function test_a_day_with_nothing_left_is_its_date_alone(): void
    {
        $this->issue->update(['window_start' => $this->now()->subDays(7)]);
        $diary = Diary::factory()->create();
        $this->feature(HomeIssueSection::Stories, $diary);
        $diary->delete();

        $day = $this->month()['days'][0];

        $this->assertSame('2026-08-27', $day['date']);
        $this->assertSame(['from' => '2026-08-21', 'to' => '2026-08-27'], $day['bornDays']);
        $this->assertSame([], $day['items']);
        $this->assertSame(0, $day['more']);
        $this->assertSame([], $day['newcomers']);
        $this->assertSame([], $day['newGroups']);
    }

    /** The page reads a room's every shown message and the month its last, so the month can name fewer days. */
    public function test_a_room_dates_a_day_of_the_month_by_its_last_message(): void
    {
        $this->issue->update(['window_start' => $this->now()->subDays(7)]);
        $room = Group::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        foreach (['2026-08-23 09:00:00', '2026-08-25 09:00:00'] as $at) {
            GroupMessage::factory()->create(['group_id' => $room->getKey(), 'created_at' => $at, 'updated_at' => $at]);
        }
        $this->feature(HomeIssueSection::Talk, $room, stats: [
            'since' => $this->now()->subDays(7)->toIso8601String(),
            'until' => $this->now()->toIso8601String(),
        ]);

        $this->assertSame(['from' => '2026-08-25', 'to' => '2026-08-25'], $this->month()['days'][0]['bornDays']);
        $this->assertSame(['from' => '2026-08-23', 'to' => '2026-08-25'], $this->page()['issue']['bornDays']);
    }

    /** Four stories, so the one born earliest is behind "more" and still widens the stretch. */
    public function test_a_day_of_stories_is_dated_by_every_one_its_gate_lets_through(): void
    {
        $this->issue->update(['window_start' => $this->now()->subDays(7)]);
        foreach (['2026-08-26 12:00:00', '2026-08-27 12:00:00', '2026-08-27 13:00:00', '2026-08-22 12:00:00'] as $rank => $at) {
            $this->feature(HomeIssueSection::Stories, Diary::factory()->create(['created_at' => $at]), rank: $rank + 1);
        }

        [$day] = $this->month()['days'];

        $this->assertSame(1, $day['more']);
        $this->assertSame(['from' => '2026-08-22', 'to' => '2026-08-27'], $day['bornDays']);
    }

    public function test_a_day_of_names_alone_is_dated_by_them(): void
    {
        $this->issue->update(['window_start' => $this->now()->subDays(7)]);
        $this->feature(HomeIssueSection::Newcomers, Member::factory()->create(['created_at' => '2026-08-24 12:00:00']));
        $this->feature(HomeIssueSection::NewGroups, Group::factory()->create(['created_at' => '2026-08-25 12:00:00']));

        $this->assertSame(['from' => '2026-08-24', 'to' => '2026-08-25'], $this->month()['days'][0]['bornDays']);
    }

    // --- the shell's props ---

    /**
     * A payload key named after a shared prop silently blanks it, and the guard that scrapes literal
     * render arrays cannot see a serializer-built payload — so this one asks the middleware itself.
     */
    public function test_no_payload_key_shadows_a_shared_prop(): void
    {
        $this->feature(HomeIssueSection::Stories, Diary::factory()->create());

        $request = Request::create('/home/2026/08/27');
        $request->setLaravelSession(app('session.store'));
        $shared = array_keys((new HandleInertiaRequests)->share($request));

        $this->assertNotEmpty($shared, 'share() answered no props — the guard has gone stale.');

        foreach ([$this->page(), $this->month()] as $payload) {
            $this->assertSame([], array_intersect(array_keys($payload), $shared));
        }
    }

    // --- helpers ---

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::NOW);
    }

    private function feature(HomeIssueSection $section, Model $source, int $rank = 1, array $stats = []): HomeIssueItem
    {
        return HomeIssueItem::factory()->forSource($source)->create([
            'home_issue_id' => $this->issue->getKey(),
            'section' => $section,
            'rank' => $rank,
            'stats' => $stats,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function say(Group $group, array $attributes = [], int $minutes = 0): GroupMessage
    {
        $at = $this->now()->subHours(2)->addMinutes($minutes);

        return GroupMessage::factory()->create([
            'group_id' => $group->getKey(),
            'created_at' => $at,
            'updated_at' => $at,
            ...$attributes,
        ]);
    }

    private function talk(Group $group): HomeIssueItem
    {
        return $this->feature(HomeIssueSection::Talk, $group, stats: [
            'since' => $this->now()->subDay()->toIso8601String(),
            'until' => $this->now()->toIso8601String(),
        ]);
    }

    private function attach(GroupMessage $message): File
    {
        $file = File::factory()->create([
            'type' => 'image/png',
            'related_entity_type' => 'groupMessage',
            'related_entity_id' => $message->getKey(),
        ]);

        GroupMessageImage::query()->create([
            'group_message_id' => $message->getKey(),
            'file_id' => $file->getKey(),
            'number' => 1,
        ]);

        return $file;
    }

    /** A room older than any window, so only the message it shows can date the burst. */
    private function featureTalkSaidAt(string $at, ?CarbonImmutable $until = null): HomeIssueItem
    {
        $room = Group::factory()->create(['created_at' => '2026-01-01 00:00:00']);
        GroupMessage::factory()->create(['group_id' => $room->getKey(), 'created_at' => $at, 'updated_at' => $at]);

        return $this->feature(HomeIssueSection::Talk, $room, stats: [
            'since' => $this->now()->subDays(7)->toIso8601String(),
            'until' => ($until ?? $this->now())->toIso8601String(),
        ]);
    }

    private function page(?HomeIssue $previous = null, ?HomeIssue $next = null): array
    {
        $issue = $this->issue->fresh();

        return HomeIssueSerializer::page(
            $issue,
            app(ShowHomeIssue::class)($this->viewer, $issue),
            $previous,
            $next,
            $this->now(),
        );
    }

    private function month(): array
    {
        $issues = collect([$this->issue->fresh()]);

        return HomeIssueSerializer::month(
            new HomeIssueMonth(2026, 8),
            $issues,
            app(SummarizeHomeIssues::class)($this->viewer, $issues),
            null,
            null,
            [],
        );
    }
}
