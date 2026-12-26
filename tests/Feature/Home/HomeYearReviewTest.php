<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Home\Queries\YearReview;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Timeline\Actions\CreateTimelinePost;
use App\Features\Timeline\Data\TimelinePostFormData;
use App\LinkCard\LinkCardSerializer;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\LookBackPosts;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** docs/internals/home-issues.md, "The year in review". */
class HomeYearReviewTest extends TestCase
{
    use RefreshDatabase;

    private Member $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-27 00:30:00');
        config(['openpne.surface_mode' => 'modern_only']);
        $this->viewer = Member::factory()->create();
    }

    public function test_the_front_page_leads_to_the_review_around_new_year_alone(): void
    {
        foreach (['2026-02-01', '2026-05-01', '2026-12-01'] as $day) {
            $this->diary($day);
        }

        foreach (['2026-12-25' => null, '2026-12-26' => 2026, '2026-12-31' => 2026, '2027-01-01' => 2026, '2027-01-07' => 2026, '2027-01-08' => null] as $today => $year) {
            Carbon::setTestNow("$today 09:00:00");
            Cache::flush();
            // The first visit has the choice made after it is answered.
            $this->actingAs($this->viewer)->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('yearReview', null));
            $this->actingAs($this->viewer)->get('/')->assertInertia(fn (AssertableInertia $page) => $year === null
                ? $page->where('yearReview', null)
                : $page->where('yearReview', ['year' => $year, 'href' => "/home/$year", 'images' => []]));
        }
    }

    public function test_a_year_with_hardly_a_post_is_not_led_to(): void
    {
        $this->diary('2026-02-01');
        $this->diary('2026-05-01');

        $this->actingAs($this->viewer)->get('/')->assertOk();
        $this->actingAs($this->viewer)->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('yearReview', null));
    }

    public function test_a_year_is_read_once_it_is_nearly_over_and_ever_after(): void
    {
        $this->diary('2025-06-01');
        $this->diary('2026-06-01');

        foreach (['2026-12-25' => [2025], '2026-12-26' => [2025, 2026], '2027-06-01' => [2025, 2026]] as $today => $open) {
            Carbon::setTestNow("$today 09:00:00");
            foreach ([2024, 2025, 2026, 2027] as $year) {
                $this->actingAs($this->viewer)->get("/home/$year")->assertStatus(in_array($year, $open, true) ? 200 : 404);
            }
        }
    }

    public function test_a_month_has_its_edges_and_three_posts_of_as_many_members_as_there_are(): void
    {
        $one = Member::factory()->create();
        $first = $this->diary('2026-03-31 23:59:59', $one);
        DiaryComment::factory()->create(['diary_id' => $first->getKey()]);
        $second = $this->diary('2026-03-20', $one);
        DiaryComment::factory()->create(['diary_id' => $second->getKey()]);
        $this->diary('2026-03-19', $one);
        $other = $this->diary('2026-03-01 00:00:00');
        $april = $this->diary('2026-04-01 00:00:00');
        $this->diary('2025-12-31 23:59:59');
        $this->diary('2027-01-01 00:00:00');

        $this->assertSame([
            "3 diary {$other->getKey()}", "3 diary {$second->getKey()}", "3 diary {$first->getKey()}", "4 diary {$april->getKey()}",
        ], $this->told());
    }

    public function test_an_event_is_told_in_the_month_it_was_held_and_not_before(): void
    {
        $event = GroupEvent::factory()->create(['group_id' => $this->group()->getKey(), 'open_date' => '2026-08-28', 'created_at' => '2026-07-01 12:00:00']);
        GroupEvent::factory()->create(['group_id' => $this->group()->getKey(), 'open_date' => '2026-12-30', 'created_at' => '2026-07-01 12:00:00']);

        $this->assertSame(["8 event {$event->getKey()}"], $this->told());
    }

    public function test_the_choice_of_the_day_does_not_move_with_later_answers(): void
    {
        foreach ([1, 2, 3] as $n) {
            $this->diary("2026-08-1$n");
        }
        $late = $this->diary('2026-08-01');
        $order = $this->told();
        $this->assertNotContains("8 diary {$late->getKey()}", $order);

        DiaryComment::factory()->create(['diary_id' => $late->getKey()]);
        $this->assertSame($order, $this->told(fresh: false));
        $this->assertContains("8 diary {$late->getKey()}", $this->told());
    }

    public function test_what_was_made_in_the_year_is_counted_of_what_everyone_may_read(): void
    {
        $this->diary('2026-08-28', $this->viewer);
        $this->diary('2026-08-28', $this->viewer, Visibility::Friends);
        $this->diary('2025-08-28', $this->viewer);

        $this->actingAs($this->viewer)->get('/home/2026')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('counts', ['diaries' => 1, 'events' => 0, 'newMembers' => 1, 'newGroups' => 0]));
    }

    /** @return array<string, array{callable(self): Model}> */
    public static function neverThere(): array
    {
        return [
            'a diary for friends' => [fn (self $t): Model => $t->diary('2026-08-28', visibility: Visibility::Friends)],
            'a diary for its author' => [fn (self $t): Model => $t->diary('2026-08-28', visibility: Visibility::Private)],
            'a topic of a closed group' => [fn (self $t): Model => GroupTopic::factory()->create(['group_id' => $t->group(TopicReadAccess::MembersOnly)->getKey(), 'created_at' => '2026-08-28'])],
            'an event of a closed group' => [fn (self $t): Model => GroupEvent::factory()->create(['group_id' => $t->group(TopicReadAccess::MembersOnly)->getKey(), 'open_date' => '2026-08-28'])],
            'a topic whose author left' => [fn (self $t): Model => GroupTopic::factory()->create(['group_id' => $t->group()->getKey(), 'member_id' => null, 'created_at' => '2026-08-28'])],
            'a line nobody answered' => [fn (self $t): Model => TimelinePost::factory()->create(['visibility' => Visibility::Members, 'created_at' => '2026-08-28'])],
            'a post of an AI account' => [fn (self $t): Model => $t->diary('2026-08-28', Member::factory()->aiAccount($t->viewer)->create())],
        ];
    }

    #[DataProvider('neverThere')]
    public function test_what_is_never_there(callable $make): void
    {
        $source = $make($this);

        $this->assertSame([], $this->told());
        if (($author = $source->getRelationValue('member')) !== null) {
            $this->assertSame([], $this->told($author));
        }
    }

    /** Asked at every reading, so that the choice kept for the day does not outlive any of them. */
    public function test_a_post_already_chosen_goes_as_soon_as_it_may_no_longer_be_shown(): void
    {
        $changes = [
            'narrowed' => fn (Diary $diary) => $diary->update(['visibility' => Visibility::Friends]),
            'deleted' => fn (Diary $diary) => $diary->delete(),
            'login stopped' => fn (Diary $diary) => app(RejectMemberLogin::class)($diary->member, $this->viewer),
            'withdrawn' => fn (Diary $diary) => app(WithdrawMember::class)->purge($diary->member),
            'unwilling' => fn (Diary $diary) => $diary->member->setLookBackPosts(LookBackPosts::LeftOut),
            'blocks the reader' => fn (Diary $diary) => $this->block($diary->member, $this->viewer),
            'blocked by the reader' => fn (Diary $diary) => $this->block($this->viewer, $diary->member),
            'taken off' => fn (Diary $diary) => $this->actingAs($diary->member)->post("/home/look-back/diary/{$diary->getKey()}/omit")->assertNoContent(),
        ];

        foreach ($changes as $name => $change) {
            $diary = $this->diary('2026-08-28');
            $this->assertCount(1, $this->told(), $name);
            $change($diary);
            $this->assertSame([], $this->told(fresh: false), $name);
            Diary::query()->delete();
        }
    }

    public function test_a_topic_of_a_member_the_reader_blocks_is_left_out_for_that_reader_alone(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group()->getKey(), 'created_at' => '2026-08-28']);
        $this->block($this->viewer, $topic->member);

        $this->assertSame([], $this->told());
        $this->assertSame(["8 topic {$topic->getKey()}"], $this->told(Member::factory()->create()));
    }

    public function test_a_switched_off_unit_brings_nothing(): void
    {
        $this->diary('2026-08-28');
        $this->setSnsSetting(Feature::Diary->settingKey(), false);
        $this->freshRequestState();

        $this->assertSame([], $this->told());
    }

    public function test_only_the_author_or_an_administrator_takes_a_post_off_and_puts_it_back(): void
    {
        $diary = $this->diary('2026-08-28');
        $address = "/home/look-back/diary/{$diary->getKey()}";

        $this->actingAs($this->viewer)->post("$address/omit")->assertNotFound();
        $this->actingAs($this->viewer)->post('/home/look-back/member/1/omit')->assertNotFound();
        $this->assertCount(1, $this->told());

        foreach ([$diary->member, Member::factory()->administrator()->create()] as $member) {
            $this->actingAs($member)->get('/home/2026')->assertInertia(fn (AssertableInertia $page) => $page->where('months.0.stories.0.mayOmit', true));
            $this->actingAs($member)->post("$address/omit")->assertNoContent();
            $this->actingAs($member)->post("$address/omit")->assertNoContent();
            $this->assertSame([], $this->told());
            $this->actingAs($member)->post("$address/restore")->assertNoContent();
            $this->assertCount(1, $this->told());
        }
        $this->assertModelExists($diary);
    }

    public function test_a_link_to_the_review_is_drawn_as_a_card_of_the_year_or_of_its_month(): void
    {
        config(['app.url' => 'https://sns.example.com']);
        $author = Member::factory()->create();
        $this->diary('2026-05-10', $author)->update(['title' => 'By the lake']);
        app(YearReview::class)->page($this->viewer, 2026, CarbonImmutable::now());

        $this->assertSame('2026年を振り返る', $this->card('/home/2026')['title'] ?? null);
        $may = $this->card('/home/2026?month=5');
        $this->assertSame(['2026年5月を振り返る', 'By the lake'], [$may['title'] ?? null, $may['description'] ?? null]);
        // A month with nothing to read is named all the same; a year that is not open yet is not.
        $this->assertNull($this->card('/home/2026?month=6')['description'] ?? null);
        $this->assertNull($this->card('/home/2027'));

        // What a card says is the reader's own view.
        $this->block($author, $this->viewer);
        $this->freshRequestState();
        $this->assertNull($this->card('/home/2026?month=5')['description'] ?? null);
    }

    /** @return array<string, mixed>|null as the viewer sees the card of a post holding the link */
    private function card(string $path): ?array
    {
        $post = app(CreateTimelinePost::class)($this->viewer, new TimelinePostFormData("Well.\n\nhttps://sns.example.com$path", Visibility::Members));

        return LinkCardSerializer::card($post->refresh(), $this->viewer);
    }

    /** @return list<string> month, kind and id of each post, in order */
    private function told(?Member $viewer = null, bool $fresh = true): array
    {
        if ($fresh) {
            Cache::flush();
        }

        return collect(app(YearReview::class)->page($viewer ?? $this->viewer, 2026, CarbonImmutable::now())['months'] ?? [])
            ->flatMap(fn (array $month): array => array_map(fn (array $story): string => "{$month['month']} {$story['kind']} {$story['id']}", $month['stories']))
            ->all();
    }

    private function diary(string $at, ?Member $author = null, Visibility $visibility = Visibility::Members): Diary
    {
        return Diary::factory()->create([
            'member_id' => ($author ?? Member::factory()->create())->getKey(),
            'visibility' => $visibility,
            'created_at' => $at,
        ]);
    }

    private function group(TopicReadAccess $access = TopicReadAccess::Everyone): Group
    {
        return Group::factory()->create(['topic_read_access' => $access]);
    }

    private function block(Member $blocker, Member $blocked): void
    {
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $blocked->getKey(), 'created_at' => now()]);
    }
}
