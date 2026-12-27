<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Features\Home\Data\HomeIssueDay;
use App\Features\Member\Actions\AllowMemberLogin;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Features\Profile\Queries\BirthdaysOn;
use App\Models\HomeIssue;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** docs/internals/home-issues.md, "Today's birthdays". */
class HomeBirthdaysTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-28 00:30:00');
        config(['openpne.surface_mode' => 'modern_only']);
    }

    public function test_the_front_page_names_todays_birthdays_before_any_issue_and_never_the_year(): void
    {
        $viewer = Member::factory()->create();
        $member = $this->born('1990-08-28', Visibility::Members);
        $this->born('1990-08-27', Visibility::Members);
        $this->born('1990-08-29', Visibility::Members);
        $this->born('1990-09-28', Visibility::Members);

        $response = $this->actingAs($viewer)->get('/')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('home/issue')
                ->where('issue', null)
                ->where('birthdays.date', '2026-08-28')
                ->has('birthdays.people', 1)
                ->where('birthdays.people.0.id', $member->getKey())
                ->where('birthdays.people.0.name', $member->name)
                ->where('birthdays.people.0.href', "/member/{$member->getKey()}")
                ->where('birthdays.more', 0));

        $this->assertStringNotContainsString('1990', json_encode($response->inertiaProps('birthdays')));
    }

    public function test_a_day_with_no_birthday_or_a_site_with_no_birthday_field_has_none(): void
    {
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('birthdays', null));

        $this->born('1990-08-27', Visibility::Members);

        $this->actingAs($viewer)->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('birthdays', null));
    }

    public function test_a_past_days_page_carries_none(): void
    {
        $this->born('1990-08-28', Visibility::Members);
        $day = CarbonImmutable::parse('2026-08-26');
        $window = HomeIssueDay::window($day);
        HomeIssue::factory()->create(['issue_date' => $day->toDateString(), 'window_start' => $window->start, 'published_at' => $window->end]);

        $this->actingAs(Member::factory()->create())->get('/home/2026/08/26')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('home/archive')->missing('birthdays'));
    }

    public function test_only_a_birthday_every_member_may_read_is_named_whoever_reads(): void
    {
        $friendsOnly = $this->born('1990-08-28', Visibility::Friends);
        $private = $this->born('1990-08-28', Visibility::Private);
        $open = $this->born('1990-08-28', Visibility::Open);
        $members = $this->born('1990-08-28', Visibility::Members);
        $friend = Member::factory()->create();
        $this->makeFriends($friendsOnly, $friend);

        $expected = [$open->getKey(), $members->getKey()];
        foreach ([$friend, $friendsOnly, $private, $members] as $viewer) {
            $this->assertSame($expected, $this->named($viewer));
        }
    }

    /** @return array<string, array{bool, Visibility, ?Visibility, bool}> */
    public static function fieldSettings(): array
    {
        return [
            'no choice of its own, default members' => [true, Visibility::Members, null, true],
            'no choice of its own, default friends' => [true, Visibility::Friends, null, false],
            'own choice wider than the default' => [true, Visibility::Private, Visibility::Members, true],
            'not editable: an old narrow choice does not count' => [false, Visibility::Members, Visibility::Private, true],
            'not editable: an old wide choice does not count' => [false, Visibility::Private, Visibility::Members, false],
        ];
    }

    #[DataProvider('fieldSettings')]
    public function test_the_effective_visibility_follows_the_field(bool $editable, Visibility $default, ?Visibility $own, bool $named): void
    {
        $this->field()->update(['is_edit_public_flag' => $editable, 'default_visibility' => $default]);
        $member = $this->born('1990-08-28', $own);

        $this->assertSame($named ? [$member->getKey()] : [], $this->named(Member::factory()->create()));
    }

    public function test_a_member_who_blocks_the_viewer_is_not_named(): void
    {
        $blocker = $this->born('1990-08-28', Visibility::Members);
        $viewer = Member::factory()->create();
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);

        $this->assertSame([], $this->named($viewer));
        $this->assertSame([$blocker->getKey()], $this->named(Member::factory()->create()));
    }

    public function test_a_member_whose_login_is_stopped_is_not_named_until_it_is_allowed_again(): void
    {
        $viewer = Member::factory()->create();
        $banned = $this->born('1990-08-28', Visibility::Members);
        $other = $this->born('1990-08-28', Visibility::Members);

        app(RejectMemberLogin::class)($banned, $viewer);
        $this->actingAs($viewer)->get('/')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('birthdays.people', 1)
            ->where('birthdays.people.0.id', $other->getKey())
            ->where('birthdays.more', 0));

        app(AllowMemberLogin::class)($banned->refresh(), $viewer);
        $this->actingAs($viewer)->get('/')->assertInertia(fn (AssertableInertia $page) => $page->has('birthdays.people', 2));
    }

    public function test_february_29_is_kept_on_march_1_in_a_common_year_only(): void
    {
        $leapling = $this->born('2000-02-29', Visibility::Members);
        $march = $this->born('1990-03-01', Visibility::Members);
        $viewer = Member::factory()->create();

        $this->assertSame([$leapling->getKey(), $march->getKey()], $this->named($viewer, '2026-03-01'));
        $this->assertSame([], $this->named($viewer, '2026-02-28'));
        $this->assertSame([$leapling->getKey()], $this->named($viewer, '2028-02-29'));
        $this->assertSame([$march->getKey()], $this->named($viewer, '2028-03-01'));
    }

    public function test_a_cut_list_puts_friends_first_and_counts_the_rest(): void
    {
        $viewer = Member::factory()->create();
        $first = $this->born('1990-08-28', Visibility::Members);
        $this->born('1990-08-28', Visibility::Members);
        $friend = $this->born('1990-08-28', Visibility::Members);
        $this->makeFriends($viewer, $friend);

        $birthdays = app(BirthdaysOn::class)($viewer, CarbonImmutable::now(), 2);

        $this->assertSame([$friend->getKey(), $first->getKey()], $birthdays->members->map(fn (Member $member): int => $member->getKey())->all());
        $this->assertSame(1, $birthdays->more);
    }

    /** Rows brought from OpenPNE 3; the profile page reads the first. */
    public function test_the_first_of_several_rows_decides_whether_and_when_a_member_is_named(): void
    {
        $viewer = Member::factory()->create();
        $hidden = $this->born('1990-08-28', Visibility::Private);
        $this->addRow($hidden, '1990-08-28', Visibility::Members);
        $moved = $this->born('1990-08-29', Visibility::Members);
        $this->addRow($moved, '1990-08-28', Visibility::Members);
        $shown = $this->born('1990-08-28', Visibility::Members);
        $this->addRow($shown, '1990-08-28', Visibility::Private);

        $this->assertSame([$shown->getKey()], $this->named($viewer));
        $this->assertSame([$moved->getKey()], $this->named($viewer, '2026-08-29'));
    }

    /** @return list<int> */
    private function named(Member $viewer, string $day = '2026-08-28'): array
    {
        return app(BirthdaysOn::class)($viewer, CarbonImmutable::parse($day))->members
            ->map(fn (Member $member): int => $member->getKey())->all();
    }

    private function field(): Profile
    {
        return Profile::query()->where('name', 'op_preset_birthday')->first()
            ?? Profile::factory()->preset('birthday')->create([
                'form_type' => 'date',
                'is_edit_public_flag' => true,
                'default_visibility' => Visibility::Members,
            ]);
    }

    private function born(string $date, ?Visibility $visibility): Member
    {
        $member = Member::factory()->create();
        $this->addRow($member, $date, $visibility);

        return $member;
    }

    private function addRow(Member $member, string $date, ?Visibility $visibility): void
    {
        MemberProfile::factory()->create([
            'member_id' => $member->getKey(),
            'profile_id' => $this->field()->getKey(),
            'value_datetime' => $date,
            'visibility' => $visibility,
        ]);
    }

    private function makeFriends(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }
}
