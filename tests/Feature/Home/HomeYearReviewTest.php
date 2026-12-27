<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Features\GroupTalk\Actions\AddMessageReaction;
use App\Features\GroupTalk\Actions\DeleteGroupMessage;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Home\Queries\YearReview;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Timeline\Actions\CreateTimelinePost;
use App\Features\Timeline\Data\TimelinePostFormData;
use App\LinkCard\LinkCardSerializer;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DiaryImage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\LookBackPosts;
use App\Support\SnsSettingKey;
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

    public function test_one_members_many_pictures_leave_room_for_the_others(): void
    {
        $photographer = Member::factory()->create();
        foreach (range(1, 14) as $day) {
            DiaryImage::factory()->create(['diary_id' => $this->diary("2026-05-$day", $photographer)->getKey()]);
        }
        $answered = $this->diary('2026-05-21');
        DiaryComment::factory()->create(['diary_id' => $answered->getKey()]);
        $quiet = $this->diary('2026-05-20');

        $told = $this->told();
        $this->assertCount(3, $told);
        $this->assertSame(["5 diary {$quiet->getKey()}", "5 diary {$answered->getKey()}"], array_slice($told, 1));

        // And when that member would rather not, the month is still the others'.
        $photographer->setLookBackPosts(LookBackPosts::LeftOut);
        $this->assertSame(["5 diary {$quiet->getKey()}", "5 diary {$answered->getKey()}"], $this->told(fresh: false));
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

        GroupEvent::factory()->create(['group_id' => $this->group()->getKey(), 'member_id' => $this->viewer->getKey(), 'open_date' => '2026-08-28']);
        $counts = fn (): array => $this->actingAs($this->viewer)->get('/home/2026')->viewData('page')['props']['counts'];
        $this->assertSame(['diaries' => 1, 'events' => 1, 'talk' => 0, 'newMembers' => 1, 'newGroups' => 1], $counts());

        $this->setSnsSetting(Feature::Diary->settingKey(), false);
        $this->freshRequestState();
        $this->assertSame(['diaries' => 0, 'events' => 1, 'talk' => 0, 'newMembers' => 1, 'newGroups' => 1], $counts());

        // Events can be off while the groups are not.
        $this->setSnsSetting(Feature::Diary->settingKey(), true);
        $this->setSnsSetting(Feature::GroupEvent->settingKey(), false);
        $this->freshRequestState();
        $this->assertSame(['diaries' => 1, 'events' => 0, 'talk' => 0, 'newMembers' => 1, 'newGroups' => 1], $counts());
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
            'a message of a closed group' => [fn (self $t): Model => $t->message('2026-08-28', group: $t->group(TopicReadAccess::MembersOnly))],
            'a message whose author left' => [fn (self $t): Model => tap($t->message('2026-08-28'))->update(['member_id' => null])],
            'a message answered once' => [fn (self $t): Model => $t->message('2026-08-28', answers: 1)],
            'a sticker' => [fn (self $t): Model => tap($t->message('2026-08-28'))->update(['body' => '', 'sticker' => 'thanks'])],
            'a message of an AI account' => [fn (self $t): Model => $t->message('2026-08-28', Member::factory()->aiAccount($t->viewer)->create())],
            'a post of an AI account' => [fn (self $t): Model => $t->diary('2026-08-28', Member::factory()->aiAccount($t->viewer)->create())],
        ];
    }

    #[DataProvider('neverThere')]
    public function test_what_is_never_there(callable $make): void
    {
        $source = $make($this);

        $this->assertSame([], $this->told());
        if (($author = $source->getRelationValue($source instanceof GroupMessage ? 'author' : 'member')) !== null) {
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

    public function test_a_message_already_chosen_goes_as_soon_as_it_may_no_longer_be_shown(): void
    {
        $changes = [
            'group closed' => fn (GroupMessage $message) => $message->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]),
            'deleted' => fn (GroupMessage $message) => $message->delete(),
            'login stopped' => fn (GroupMessage $message) => app(RejectMemberLogin::class)($message->author, $this->viewer),
            'withdrawn' => fn (GroupMessage $message) => app(WithdrawMember::class)->purge($message->author),
            'unwilling' => fn (GroupMessage $message) => $message->author->setLookBackPosts(LookBackPosts::LeftOut),
            'blocks the reader' => fn (GroupMessage $message) => $this->block($message->author, $this->viewer),
            'blocked by the reader' => fn (GroupMessage $message) => $this->block($this->viewer, $message->author),
            'taken off' => fn (GroupMessage $message) => $this->actingAs($message->author)->post("/home/look-back/groupMessage/{$message->getKey()}/omit")->assertNoContent(),
            'talk switched off' => function (): void {
                $this->setSnsSetting(Feature::GroupTalk->settingKey(), false);
                $this->freshRequestState();
            },
        ];

        foreach ($changes as $name => $change) {
            $message = $this->message('2026-08-28');
            $this->assertSame(["8 talk {$message->getKey()}"], $this->told(), $name);
            $change($message);
            $this->assertSame([], $this->told(fresh: false), $name);
            GroupMessage::query()->delete();
        }
    }

    /** The room is open to every member, so that who has joined it makes no difference. */
    public function test_everybody_meets_the_same_messages(): void
    {
        $message = $this->message('2026-08-28');

        $this->assertSame(["8 talk {$message->getKey()}"], $this->told());
        $this->assertSame($this->stories($this->viewer), $this->stories($message->author, fn (array $story): array => [...$story, 'mayOmit' => false]));
        $this->actingAs($this->viewer)->get($this->stories($this->viewer)[0]['href'])->assertOk();
    }

    public function test_only_the_author_or_an_administrator_takes_a_message_off_and_puts_it_back(): void
    {
        $message = $this->message('2026-08-28');
        $address = "/home/look-back/groupMessage/{$message->getKey()}";
        $this->actingAs($this->viewer)->post("$address/omit")->assertNotFound();

        foreach ([$message->author, Member::factory()->administrator()->create()] as $member) {
            $this->actingAs($member)->post("$address/omit")->assertNoContent();
            $this->assertSame([], $this->told());
            $this->assertTrue($this->stories($member)[0]['omitted']);
            $this->actingAs($member)->post("$address/restore")->assertNoContent();
            $this->assertCount(1, $this->told());
        }
        $this->assertModelExists($message);
    }

    public function test_talk_fills_what_the_posts_of_a_month_leave_and_more_where_a_site_talks(): void
    {
        foreach (['2026-05-01', '2026-05-02'] as $day) {
            $this->diary($day);
        }
        foreach (['2026-05-11', '2026-05-12', '2026-05-13', '2026-05-14'] as $day) {
            $this->message($day);
        }
        $kinds = fn (): array => array_count_values(array_map(fn (string $told): string => explode(' ', $told)[1], $this->told()));
        $this->assertSame(['diary' => 2, 'talk' => 1], $kinds());

        // Ten times as much is said as is posted.
        $room = $this->group();
        GroupMessage::factory()->count(20)->create(['group_id' => $room->getKey(), 'created_at' => '2026-02-01', 'member_id' => Member::factory()->aiAccount($this->viewer)->create()->getKey()]);
        $this->assertSame(['diary' => 2, 'talk' => 1], $kinds());
        GroupMessage::factory()->count(20)->create(['group_id' => $room->getKey(), 'created_at' => '2026-02-01']);
        $this->assertSame(['diary' => 2, 'talk' => 2], $kinds());

        // A month of posts alone is as it would be without any talk.
        $this->diary('2026-05-03');
        $this->diary('2026-05-04');
        $this->assertSame(['diary' => 3], $kinds());
    }

    public function test_the_pictures_of_one_day_leave_room_for_the_other_days(): void
    {
        $room = $this->group();
        $one = Member::factory()->create();
        $later = $this->message('2026-05-10', $one, $room);
        $last = $this->message('2026-05-11', group: $room);
        $outing = array_map(fn (): GroupMessage => $this->message('2026-05-20', $one, $room, pictures: 1), range(1, 14));

        $told = $this->told();
        $this->assertCount(3, $told);
        $this->assertCount(1, array_intersect($told, array_map(fn (GroupMessage $message): string => "5 talk {$message->getKey()}", $outing)));
        $this->assertSame(["5 talk {$later->getKey()}", "5 talk {$last->getKey()}"], array_slice($told, 0, 2));
    }

    public function test_a_message_is_read_with_what_was_said_around_it(): void
    {
        $question = $this->message('2026-08-28 10:00:00', answers: 0);
        $message = $this->message('2026-08-28 12:00:00', group: $question->group, answers: 0);
        $message->update(['in_reply_to_id' => $question->getKey()]);
        $answers = [];
        foreach (['One', 'Two', 'Three'] as $n => $body) {
            $answers[] = GroupMessage::factory()->create(['group_id' => $question->group_id, 'in_reply_to_id' => $message->getKey(), 'body' => $body, 'created_at' => "2026-08-28 12:0$n:30"]);
        }
        $lines = fn (): array => array_map(fn (array $line): array => [$line['id'], $line['before']], $this->stories($this->viewer)[0]['lines']);

        $this->assertSame(["8 talk {$message->getKey()}"], $this->told());
        $this->assertSame([[$question->getKey(), true], [$answers[0]->getKey(), false], [$answers[1]->getKey(), false]], $lines());

        // Each of them is held to the same as the message itself.
        $answers[0]->author->setLookBackPosts(LookBackPosts::LeftOut);
        $this->block($question->author, $this->viewer);
        $this->assertSame([[$answers[1]->getKey(), false], [$answers[2]->getKey(), false]], $lines());
        $answers[1]->delete();
        $answers[2]->delete();
        $this->assertSame([], $lines());
    }

    public function test_what_answers_something_else_is_no_answer(): void
    {
        $sad = $this->message('2026-08-20', answers: 0);
        $glad = $this->message('2026-08-28 10:00:00', group: $sad->group, answers: 0);
        $say = fn (string $at, ?GroupMessage $to = null): GroupMessage => GroupMessage::factory()->create(['group_id' => $sad->group_id, 'in_reply_to_id' => $to?->getKey(), 'created_at' => $at]);
        $say('2026-08-28 10:05:00', $sad);
        $said = $say('2026-08-28 10:06:00');
        foreach (Member::factory()->count(2)->create() as $member) {
            app(AddMessageReaction::class)($member, $glad, '❤️');
        }

        $this->assertSame(["8 talk {$glad->getKey()}"], $this->told());
        $this->assertSame([$said->getKey()], array_column($this->stories($this->viewer)[0]['lines'], 'id'));

        // An answer that names it, however late, takes the place of what only followed.
        $late = $say('2026-09-20', $glad);
        $this->told();
        $this->assertSame([$late->getKey()], array_column($this->stories($this->viewer)[0]['lines'], 'id'));
    }

    public function test_one_conversation_is_one_entry(): void
    {
        $question = $this->message('2026-08-28 10:00:00', answers: 0);
        foreach (['2026-08-28 10:01:00', '2026-08-28 10:02:00'] as $at) {
            $this->message($at, group: $question->group)->update(['in_reply_to_id' => $question->getKey()]);
        }

        $this->assertCount(1, $this->told());
    }

    public function test_answers_are_counted_by_who_else_gave_them(): void
    {
        $message = $this->message('2026-08-31 23:58:00', answers: 0);
        $answer = fn (Member $by): GroupMessage => GroupMessage::factory()->create(['group_id' => $message->group_id, 'member_id' => $by->getKey(), 'in_reply_to_id' => $message->getKey(), 'created_at' => '2026-09-01']);
        $one = Member::factory()->create();
        array_map($answer, [$message->author, $message->author, $one, $one]);
        $this->assertSame([], $this->told());

        $answer(Member::factory()->create());
        $this->assertSame(["8 talk {$message->getKey()}"], $this->told());
    }

    public function test_a_long_message_shows_that_it_goes_on(): void
    {
        $this->message('2026-08-28')->update(['body' => str_repeat('長い文章です。', 100)]);

        $this->told();
        $this->assertStringEndsWith('…', $this->stories($this->viewer)[0]['headline']);
    }

    public function test_pictures_without_a_word_are_told_as_such(): void
    {
        $message = $this->message('2026-05-10', pictures: 4);
        $message->update(['body' => '']);

        $this->told();
        $story = $this->stories($this->viewer)[0];
        $this->assertSame([true, true, 3], [$story['wordless'], $story['leads'], count($story['images'])]);
        config(['app.url' => 'https://sns.example.com']);
        $this->assertNull($this->card('/home/2026?month=5')['description'] ?? null);
    }

    public function test_a_topic_of_a_member_the_reader_blocks_is_left_out_for_that_reader_alone(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group()->getKey(), 'created_at' => '2026-08-28']);
        $this->block($this->viewer, $topic->member);

        $this->assertSame([], $this->told());
        $this->assertSame(["8 topic {$topic->getKey()}"], $this->told(Member::factory()->create()));
    }

    /** What others said is in it, and each of them is asked in the talk itself. */
    public function test_a_topic_kept_from_talk_is_not_there(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group()->getKey(), 'created_at' => '2026-04-01']);
        $this->assertCount(1, $this->told());
        $message = GroupMessage::factory()->create(['group_id' => $topic->group_id]);
        $topic->forceFill(['talk_from_id' => $message->getKey(), 'talk_to_id' => $message->getKey()])->save();
        $this->assertSame([], $this->told());

        app(DeleteGroupMessage::class)->purge($message);
        $this->assertNull($topic->refresh()->talk_from_id);
        $this->assertSame([], $this->told());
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

    public function test_a_post_taken_off_is_met_again_only_by_who_may_put_it_back(): void
    {
        $diary = $this->diary('2026-08-28');
        $this->diary('2026-08-01');
        $address = "/home/look-back/diary/{$diary->getKey()}";
        $this->actingAs($diary->member)->post("$address/omit")->assertNoContent();

        // Also in a choice made while it is off, which for a year that is over stands for a month.
        Carbon::setTestNow('2027-02-01 09:00:00');
        $this->assertCount(1, $this->told());
        $this->actingAs($this->viewer)->get('/home/2026')->assertInertia(fn (AssertableInertia $page) => $page->has('months.0.stories', 1)->where('months.0.stories.0.omitted', false));
        $this->actingAs($diary->member)->get('/home/2026')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('months.0.stories', 2)->where('months.0.stories.1.id', $diary->getKey())->where('months.0.stories.1.omitted', true));

        $this->actingAs($diary->member)->post("$address/restore")->assertNoContent();
        $this->assertCount(2, $this->told(fresh: false));
    }

    public function test_a_member_on_classic_can_keep_their_posts_out(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);

        $this->actingAs($this->viewer)->get('/member/config?category=general')->assertOk()->assertSee('name="look_back" value="left_out"', false);
        $this->post('/member/config/look-back', ['look_back' => 'left_out'])->assertRedirect('/member/config?category=general');
        $this->assertSame(LookBackPosts::LeftOut, $this->viewer->fresh()->lookBackPosts());
    }

    public function test_a_site_that_leaves_the_block_out_has_no_review_at_all(): void
    {
        config(['app.url' => 'https://sns.example.com', 'openpne.surface_mode' => 'classic_default']);
        $this->diary('2026-05-10');
        $this->assertCount(1, $this->told());
        $this->setSnsSetting(SnsSettingKey::HomeBlocks, 'issue:-yearReview');
        $this->freshRequestState();

        $this->actingAs($this->viewer)->get('/home/2026')->assertNotFound();
        $this->assertNull($this->card('/home/2026'));
        $this->get('/member/config?category=general')->assertOk()->assertDontSee('look_back');
        config(['openpne.surface_mode' => 'modern_only']);
        $this->get('/member/config')->assertInertia(fn (AssertableInertia $page) => $page->missing('form.lookBack'));
    }

    public function test_the_timeline_is_offered_only_while_it_takes_posts(): void
    {
        $this->diary('2026-05-10');
        foreach ([true, false] as $on) {
            $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, $on);
            $this->freshRequestState();
            $this->actingAs($this->viewer)->get('/home/2026')->assertInertia(fn (AssertableInertia $page) => $page->where('canPostToTimeline', $on));
        }
    }

    public function test_cards_of_many_months_ask_no_more_than_the_card_of_one(): void
    {
        config(['app.url' => 'https://sns.example.com']);
        foreach (range(1, 6) as $month) {
            $this->diary("2026-0$month-05");
        }
        app(YearReview::class)->page($this->viewer, 2026, CarbonImmutable::now());
        $asked = function (int $links): int {
            TimelinePost::query()->delete();
            foreach (range(1, $links) as $month) {
                app(CreateTimelinePost::class)($this->viewer, new TimelinePostFormData("Well.\n\nhttps://sns.example.com/home/2026?month=$month", Visibility::Members));
            }
            $this->freshRequestState();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->viewer)->get('/timeline')->assertOk();

            return count(DB::getQueryLog());
        };

        $asked(1);
        $this->assertSame($asked(1), $asked(6));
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
        // Nor is one with nothing in it, whose page is not found.
        $this->assertNull($this->card('/home/2024'));
        app(YearReview::class)->page($this->viewer, 2024, CarbonImmutable::now());
        $this->freshRequestState();
        $this->assertNull($this->card('/home/2024?month=3'));

        // What a card says is the reader's own view.
        $this->diary('2026-06-10');
        Cache::flush();
        app(YearReview::class)->page($this->viewer, 2026, CarbonImmutable::now());
        $this->block($author, $this->viewer);
        $this->freshRequestState();
        $may = $this->card('/home/2026?month=5');
        $this->assertSame(['2026年5月を振り返る', null], [$may['title'] ?? null, $may['description'] ?? null]);

        config(['openpne.surface_mode' => 'classic_only']);
        $this->assertNull($this->card('/home/2026'));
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

    /** @return list<array> of the choice as it stands */
    private function stories(Member $viewer, ?callable $as = null): array
    {
        return array_map($as ?? fn (array $story): array => $story, array_merge(...array_column(app(YearReview::class)->page($viewer, 2026, CarbonImmutable::now())['months'] ?? [], 'stories')));
    }

    /** With no picture, answered as often as makes it worth coming back to; the answers are out of what is told themselves. */
    private function message(string $at, ?Member $author = null, ?Group $group = null, int $answers = 2, int $pictures = 0): GroupMessage
    {
        $message = GroupMessage::factory()->create([
            'group_id' => ($group ?? $this->group())->getKey(),
            'member_id' => ($author ?? Member::factory()->create())->getKey(),
            'created_at' => $at,
        ]);
        if ($pictures === 0) {
            GroupMessage::factory()->count($answers)->create(['group_id' => $message->group_id, 'in_reply_to_id' => $message->getKey(), 'created_at' => $at]);
        }
        for ($number = 1; $number <= $pictures; $number++) {
            GroupMessageImage::factory()->create([
                'group_message_id' => $message->getKey(),
                'file_id' => File::factory()->create(['related_entity_type' => $message->getMorphClass(), 'related_entity_id' => $message->getKey()])->getKey(),
                'number' => $number,
            ]);
        }

        return $message;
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
