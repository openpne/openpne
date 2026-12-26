<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Home\Queries\OnThisDay;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Features\Member\Actions\WithdrawMember;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\OnThisDayPosts;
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

/** docs/internals/home-issues.md, "On this day". */
class HomeOnThisDayTest extends TestCase
{
    use RefreshDatabase;

    private Member $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-28 00:30:00');
        config(['openpne.surface_mode' => 'modern_only']);
        $this->viewer = Member::factory()->create();
    }

    public function test_the_front_page_brings_back_a_post_of_the_same_day_before_any_issue(): void
    {
        $diary = $this->diary('2023-08-28 23:59:59');

        $this->actingAs($this->viewer)->get('/')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('issue', null)
                ->where('onThisDay.today', '2026-08-28')
                ->where('onThisDay.day', '2023-08-28')
                ->where('onThisDay.years', 3)
                ->where('onThisDay.story.id', $diary->getKey())
                ->where('onThisDay.mayOmit', false));
    }

    public function test_with_nothing_of_the_day_the_nearest_of_the_week_before_stays_and_no_older_or_later_one(): void
    {
        $this->diary('2023-08-21 12:00:00');
        $this->diary('2023-08-29 00:00:00');
        $this->diary('2026-08-27 12:00:00');
        $this->assertNull($this->chosen());

        $this->diary('2024-08-22 12:00:00');
        $near = $this->diary('2024-08-25 12:00:00');
        $this->assertSame($near->getKey(), $this->chosen()?->getKey());

        // The next day has one of its own.
        $this->assertSame('2023-08-29', $this->chosen('2026-08-29')?->created_at->toDateString());
    }

    public function test_across_new_year_the_years_are_counted_from_the_day_brought_back(): void
    {
        $this->diary('2024-12-30 12:00:00');

        $story = app(OnThisDay::class)($this->viewer, CarbonImmutable::parse('2027-01-02'));

        $this->assertSame([2, '2024-12-30'], [$story?->years, $story?->day->toDateString()]);
    }

    public function test_february_29_is_kept_on_march_1_in_a_common_year_only(): void
    {
        $leap = $this->diary('2024-02-29 12:00:00');

        $this->assertNull($this->chosen('2027-02-28'));
        $this->assertSame($leap->getKey(), $this->chosen('2027-03-01')?->getKey());
        $this->assertSame($leap->getKey(), $this->chosen('2028-02-29')?->getKey());
    }

    public function test_an_event_comes_back_on_the_day_it_was_held(): void
    {
        $event = GroupEvent::factory()->create(['group_id' => $this->group()->getKey(), 'open_date' => '2024-08-28', 'created_at' => '2024-07-01 12:00:00']);

        $this->assertTrue($event->is($this->chosen()));
        $this->assertNull($this->chosen('2027-07-01'));
    }

    public function test_the_choice_of_the_day_does_not_move_with_later_answers(): void
    {
        $first = $this->diary('2023-08-28 13:00:00');
        $second = $this->diary('2023-08-28 12:00:00');
        $this->assertTrue($first->is($this->chosen()));

        DiaryComment::factory()->create(['diary_id' => $second->getKey()]);
        $this->assertTrue($first->is($this->chosen(fresh: false)));
        $this->assertTrue($second->is($this->chosen()));
    }

    /** @return array<string, array{callable(self): Model}> */
    public static function neverBack(): array
    {
        return [
            'a diary for friends' => [fn (self $t): Model => $t->diary('2023-08-28', visibility: Visibility::Friends)],
            'a diary for its author' => [fn (self $t): Model => $t->diary('2023-08-28', visibility: Visibility::Private)],
            'a topic of a closed group' => [fn (self $t): Model => GroupTopic::factory()->create(['group_id' => $t->group(TopicReadAccess::MembersOnly)->getKey(), 'created_at' => '2023-08-28'])],
            'an event of a closed group' => [fn (self $t): Model => GroupEvent::factory()->create(['group_id' => $t->group(TopicReadAccess::MembersOnly)->getKey(), 'open_date' => '2023-08-28'])],
            'a topic whose author left' => [fn (self $t): Model => GroupTopic::factory()->create(['group_id' => $t->group()->getKey(), 'member_id' => null, 'created_at' => '2023-08-28'])],
            'a line nobody answered' => [fn (self $t): Model => TimelinePost::factory()->create(['visibility' => Visibility::Members, 'created_at' => '2023-08-28'])],
            'a post of an AI account' => [fn (self $t): Model => $t->diary('2023-08-28', Member::factory()->aiAccount($t->viewer)->create())],
        ];
    }

    #[DataProvider('neverBack')]
    public function test_what_never_comes_back(callable $make): void
    {
        $source = $make($this);

        $this->assertNull($this->chosen());
        if (($author = $source->getRelationValue('member')) !== null) {
            $this->assertNull(app(OnThisDay::class)($author, CarbonImmutable::now()));
        }
    }

    /** Asked at every reading, so that the choice kept for the day does not outlive any of them. */
    public function test_a_story_already_chosen_goes_as_soon_as_it_may_no_longer_be_shown(): void
    {
        $changes = [
            'narrowed' => fn (Diary $diary) => $diary->update(['visibility' => Visibility::Friends]),
            'deleted' => fn (Diary $diary) => $diary->delete(),
            'login stopped' => fn (Diary $diary) => app(RejectMemberLogin::class)($diary->member, $this->viewer),
            'withdrawn' => fn (Diary $diary) => app(WithdrawMember::class)->purge($diary->member),
            'unwilling' => fn (Diary $diary) => $diary->member->setOnThisDayPosts(OnThisDayPosts::LeftOut),
            'blocks the reader' => fn (Diary $diary) => $this->block($diary->member, $this->viewer),
            'blocked by the reader' => fn (Diary $diary) => $this->block($this->viewer, $diary->member),
            'taken off' => fn (Diary $diary) => $this->actingAs($diary->member)->post("/home/on-this-day/diary/{$diary->getKey()}/omit")->assertNoContent(),
        ];

        foreach ($changes as $name => $change) {
            $diary = $this->diary('2023-08-28');
            $this->assertTrue($diary->is($this->chosen()), $name);
            $change($diary);
            $this->assertNull($this->chosen(fresh: false), $name);
            Diary::query()->delete();
        }
    }

    public function test_a_topic_of_a_member_the_reader_blocks_is_left_out_for_that_reader_alone(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group()->getKey(), 'created_at' => '2023-08-28']);
        $this->block($this->viewer, $topic->member);

        $this->assertNull($this->chosen());
        $this->assertTrue($topic->is(app(OnThisDay::class)(Member::factory()->create(), CarbonImmutable::now())?->source()));
    }

    public function test_a_switched_off_unit_brings_nothing_back(): void
    {
        $this->diary('2023-08-28');
        $this->setSnsSetting(Feature::Diary->settingKey(), false);
        $this->freshRequestState();

        $this->assertNull($this->chosen());
    }

    public function test_only_the_author_or_an_administrator_takes_a_post_off_and_puts_it_back(): void
    {
        $diary = $this->diary('2023-08-28');
        $address = "/home/on-this-day/diary/{$diary->getKey()}";

        $this->actingAs($this->viewer)->post("$address/omit")->assertNotFound();
        $this->actingAs($this->viewer)->post('/home/on-this-day/member/1/omit')->assertNotFound();
        $this->assertNotNull($this->chosen());

        foreach ([$diary->member, Member::factory()->administrator()->create()] as $member) {
            $this->actingAs($member)->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('onThisDay.mayOmit', true));
            $this->actingAs($member)->post("$address/omit")->assertNoContent();
            $this->actingAs($member)->post("$address/omit")->assertNoContent();
            $this->assertNull($this->chosen());
            $this->actingAs($member)->post("$address/restore")->assertNoContent();
            $this->assertNotNull($this->chosen());
        }
        $this->assertModelExists($diary);
    }

    private function chosen(string $day = '2026-08-28 00:30:00', bool $fresh = true): ?Model
    {
        if ($fresh) {
            Cache::flush();
        }

        return app(OnThisDay::class)($this->viewer, CarbonImmutable::parse($day))?->source();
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
