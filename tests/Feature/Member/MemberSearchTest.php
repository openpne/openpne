<?php

namespace Tests\Feature\Member;

use App\Features\Member\Queries\SearchMembers;
use App\Features\Member\Queries\VisibleSelfIntroductions;
use App\Features\Profile\Queries\FieldRows;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Models\ProfileOption;
use App\Support\PreferenceKey;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class MemberSearchTest extends TestCase
{
    use RefreshDatabase;

    private const AGED_30 = '1996-05-03';

    private const THIRTIES = ['min' => '25', 'max' => '35'];

    public function test_search_requires_login(): void
    {
        $this->get('/member/search')->assertRedirect('/login');
    }

    public function test_the_classic_page_shows_each_member_with_what_the_viewer_may_see(): void
    {
        $this->travelTo(today()->setTime(12, 0)); // away from midnight, so the fixtures and the request share a day
        $viewer = Member::factory()->create();
        $intro = $this->selfIntroProfile();
        // Newest member first, so the bands come out in the other order.
        Member::factory()->aiAccount()->create(['name' => 'Zula Bot']);
        $this->memberWithIntro($intro, 'Friends only.', Visibility::Friends)->update(['name' => 'Zula Never']);
        $this->memberWithIntro($intro, 'Baker.')->forceFill(['name' => 'Zula Week', 'last_login_at' => now()->subDays(7)])->save();
        $this->memberWithIntro($intro, 'Runner and cook.')->forceFill(['name' => 'Zula Yesterday', 'last_login_at' => now()->subDay()->endOfDay()])->save();
        Member::factory()->create(['name' => 'Zula Today', 'last_login_at' => now()->startOfDay()]);
        Member::factory()->create(['name' => 'Alice']);

        $html = (string) $this->actingAs($viewer)->get('/member/search?name=Zula')
            ->assertOk()
            ->assertSee('page_member_search')
            ->assertSeeInOrder(['Zula Today', 'Today', 'Zula Yesterday', 'Runner and cook.', 'Yesterday', 'Zula Week', 'Baker.', '7 days ago', 'Zula Never', 'Not logged in yet', 'Zula Bot'])
            ->assertDontSee('Alice')
            ->assertDontSee('Friends only.')
            ->getContent();

        // None for the AI account, which does not log in.
        $this->assertSame(4, substr_count($html, '<th>Last login</th>'));
        $this->assertSame(1, substr_count($html, 'Not logged in yet'));
        // _partsSearchResultList.php sizes the photo cell by the row count, so a member with a
        // visible self-introduction spans one row more than one without.
        $this->assertSame(2, substr_count($html, '<td rowspan="3" class="photo">'));
        $this->assertSame(2, substr_count($html, '<td rowspan="2" class="photo">'));

        $this->get('/member/search')->assertOk()->assertSee('Alice');
    }

    public function test_the_modern_page_carries_the_same(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $this->travelTo(today()->setTime(12, 0));
        $viewer = Member::factory()->create();
        $human = $this->memberWithIntro($this->selfIntroProfile(), 'Nice to meet you');
        $human->forceFill(['name' => 'Zula Human', 'last_login_at' => now()->subDays(3)->setTime(23, 59)])->save();
        $bot = Member::factory()->aiAccount($viewer)->create(['name' => 'Zula Bot']);

        $rows = fn (string $query, int $total) => $this->actingAs($viewer)->get('/member/search'.$query)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/search')
                ->has('profiles')
                ->where('members.meta.total', $total)
                ->where('members.data.0.id', $bot->getKey())
                ->where('members.data.0.lastLogin', null)
                ->where('members.data.0.selfIntroduction', null)
                ->where('members.data.1.id', $human->getKey())
                ->where('members.data.1.lastLogin', '3 days ago')
                ->where('members.data.1.selfIntroduction', 'Nice to meet you'));
        $rows('?name=Zula', 2);
        $rows('', 3);
    }

    public function test_modern_search_says_whether_the_viewer_may_invite(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $viewer = Member::factory()->create();

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->actingAs($viewer)->get('/member/search')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canInvite', true));

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'admin_only');
        $this->actingAs($viewer)->get('/member/search')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canInvite', false));
    }

    public function test_the_age_is_offered_only_while_the_birthday_field_is_searchable(): void
    {
        $viewer = Member::factory()->create();
        Member::factory()->count(2)->create();
        $expect = function (bool $offered, array $criteria, int $total) use ($viewer): void {
            config(['openpne.surface_mode' => 'classic_default']);
            $classic = $this->actingAs($viewer)->get('/member/search')->assertOk();
            $offered ? $classic->assertSee('age_min') : $classic->assertDontSee('age_min');

            config(['openpne.surface_mode' => 'modern_default']);
            $this->get('/member/search')->assertInertia(fn (AssertableInertia $page) => $page->where('showAge', $offered));
            $this->get('/member/search?age[min]=20&age[max]=30')->assertInertia(fn (AssertableInertia $page) => $page
                ->where('showAge', $offered)
                ->where('criteria.age', $criteria)
                ->where('members.meta.total', $total));
        };

        // A query from before the criterion was taken away is dropped with it.
        $expect(false, [], 3);
        $birthday = $this->birthdayProfile();
        $expect(true, ['min' => '20', 'max' => '30'], 0);
        $birthday->update(['is_disp_search' => false]);
        $expect(false, [], 3);
    }

    public function test_each_kind_of_field_is_matched_by_what_it_stores(): void
    {
        $viewer = Member::factory()->create(['name' => 'Viewer']);
        $match = Member::factory()->create(['name' => 'Alice Archer']);
        $other = Member::factory()->create(['name' => 'Bob Cook']);
        // Has all that is searched for, and shows it to nobody.
        $hiding = Member::factory()->create(['name' => 'Carol']);
        $hidden = ['visibility' => Visibility::Private];

        $input = Profile::factory()->create(['form_type' => 'input']);
        $sex = Profile::factory()->preset('sex')->create(['form_type' => 'select']);
        $country = Profile::factory()->preset('country')->create(['form_type' => 'country_select']);
        $anniversary = Profile::factory()->create(['name' => 'anniversary', 'form_type' => 'date']);
        foreach ([[$input, 'I love photography', 'Cooking enthusiast'], [$sex, 'Female', 'Man'], [$country, 'JP', 'US'], [$anniversary, '2010-06-15', '1999-01-01']] as [$profile, $wanted, $unwanted]) {
            $this->fill($match, $profile, ['value' => $wanted]);
            $this->fill($other, $profile, ['value' => $unwanted]);
            $this->fill($hiding, $profile, ['value' => $wanted, ...$hidden]);
            // The same words in another field are no match.
            $this->fill($other, Profile::factory()->create(['form_type' => $profile->form_type]), ['value' => $wanted]);
        }
        $select = Profile::factory()->create(['form_type' => 'select']);
        $checkbox = Profile::factory()->create(['form_type' => 'checkbox']);
        $chosen = [];
        foreach (['select' => $select, 'checkbox' => $checkbox] as $kind => $profile) {
            foreach ([$match, $other] as $member) {
                $option = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
                $this->fill($member, $profile, ['value' => '', 'profile_option_id' => $option->getKey()]);
                $chosen[$kind][] = (string) $option->getKey();
            }
            $this->fill($hiding, $profile, ['value' => '', 'profile_option_id' => $chosen[$kind][0], ...$hidden]);
        }

        $found = [
            'name' => $this->search($viewer, name: 'Archer'),
            'input, in part' => $this->search($viewer, profile: [$input->getKey() => 'photo']),
            'preset select, by its key' => $this->search($viewer, profile: [$sex->getKey() => 'Female']),
            'country, by its code' => $this->search($viewer, profile: [$country->getKey() => 'JP']),
            'select, by its option' => $this->search($viewer, profile: [$select->getKey() => $chosen['select'][0]]),
            'checkbox' => $this->search($viewer, profile: [$checkbox->getKey() => [$chosen['checkbox'][0]]]),
            'date' => $this->search($viewer, date: [$anniversary->getKey() => ['from' => '2010-01-01', 'to' => '2010-12-31']]),
        ];
        $this->assertSame(array_fill_keys(array_keys($found), [$match->getKey()]), array_map($this->ids(...), $found));
        // Any one of several boxes is enough.
        $this->assertEqualsCanonicalizing([$match->getKey(), $other->getKey()], $this->ids($this->search($viewer, profile: [$checkbox->getKey() => $chosen['checkbox']])));
    }

    public function test_a_birthday_is_searched_by_month_and_day_and_never_by_year(): void
    {
        $viewer = Member::factory()->create();
        $birthday = $this->birthdayProfile();
        $born = [];
        foreach (['1990-05-03', '1960-05-03', '1990-06-15', '1990-12-20', '1985-01-10'] as $date) {
            $born[$date] = $this->memberWithBirthday($birthday, $date)->getKey();
        }
        $all = [$viewer->getKey(), ...array_values($born)];
        $within = fn (string $fromMonth, string $fromDay, string $toMonth, string $toDay): array => $this->ids($this->search($viewer, monthday: [$birthday->getKey() => [
            'from_month' => $fromMonth, 'from_day' => $fromDay, 'to_month' => $toMonth, 'to_day' => $toDay,
        ]]));

        $this->assertEqualsCanonicalizing([$born['1990-05-03'], $born['1960-05-03']], $within('5', '1', '5', '31'));
        // Over the end of the year.
        $this->assertEqualsCanonicalizing([$born['1990-12-20'], $born['1985-01-10']], $within('12', '1', '1', '31'));
        // No such day, so no bound and here no criterion.
        $this->assertEqualsCanonicalizing($all, $within('2', '31', '2', '31'));
        // A range of dates is not taken for a birthday, so the birth year cannot be probed.
        $this->assertEqualsCanonicalizing($all, $this->ids($this->search($viewer, date: [$birthday->getKey() => ['from' => '1990-01-01', 'to' => '1990-12-31']])));
    }

    public function test_a_value_is_found_only_by_those_who_may_see_it(): void
    {
        [$friend, $stranger] = Member::factory()->count(2)->create()->all();
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_edit_public_flag' => true]);
        $birthday = $this->birthdayProfile();
        [$open, $forFriends, $private, $blocking] = array_map(
            fn (Visibility $visibility): Member => $this->fill(
                $this->memberWithValue($profile, 'mutual-interest', ['visibility' => $visibility]),
                $birthday, ['value' => '', 'value_datetime' => '1990-05-03 00:00:00', 'visibility' => $visibility],
            ),
            [Visibility::Members, Visibility::Friends, Visibility::Private, Visibility::Members],
        );
        $this->makeFriends($forFriends, $friend);
        $this->makeFriends($private, $friend);
        $this->block($blocking, $stranger);

        foreach ([
            'a text' => fn (Member $viewer) => $this->search($viewer, profile: [$profile->getKey() => 'mutual']),
            'a birthday' => fn (Member $viewer) => $this->search($viewer, monthday: [$birthday->getKey() => ['from_month' => '5', 'from_day' => '1', 'to_month' => '5', 'to_day' => '31']]),
        ] as $what => $search) {
            $this->assertEqualsCanonicalizing([$open->getKey()], $this->ids($search($stranger)), $what);
            $this->assertEqualsCanonicalizing([$open->getKey(), $forFriends->getKey(), $blocking->getKey()], $this->ids($search($friend)), $what);
            $this->assertEqualsCanonicalizing([$open->getKey(), $private->getKey(), $blocking->getKey()], $this->ids($search($private)), $what);
        }
    }

    public function test_a_forcibly_private_field_is_hidden_from_the_search_form(): void
    {
        $forced = Profile::factory()->create(['default_visibility' => Visibility::Private, 'is_edit_public_flag' => false, 'is_disp_search' => true]);
        $normal = Profile::factory()->create(['is_disp_search' => true]);

        $names = app(SearchMembers::class)->searchableProfiles()->pluck('id')->all();
        $this->assertNotContains($forced->getKey(), $names);
        $this->assertContains($normal->getKey(), $names);
    }

    public function test_a_self_introduction_is_given_only_to_those_who_may_see_it(): void
    {
        [$friend, $stranger, $silent] = Member::factory()->count(3)->create()->all();
        // The field is not registered yet: nobody has one, and nothing fails.
        $this->assertSame([], $this->visibleIntros($stranger, $silent));

        $profile = $this->selfIntroProfile();
        $open = $this->memberWithIntro($profile, 'Hello there');
        $forFriends = $this->memberWithIntro($profile, 'Friends only', Visibility::Friends);
        $private = $this->memberWithIntro($profile, 'Just me', Visibility::Private);
        $blocking = $this->memberWithIntro($profile, 'Blocked');
        $empty = $this->memberWithIntro($profile, '');
        $this->makeFriends($forFriends, $friend);
        $this->makeFriends($private, $friend);
        $this->block($blocking, $stranger);
        $seen = fn (Member $viewer): array => $this->visibleIntros($viewer, $open, $forFriends, $private, $blocking, $empty, $silent);
        $everyones = [$open->getKey() => 'Hello there'];
        $unblocked = [$blocking->getKey() => 'Blocked'];

        $this->assertEquals($everyones, $seen($stranger));
        $this->assertEquals($everyones + $unblocked + [$forFriends->getKey() => 'Friends only'], $seen($friend));
        $this->assertEquals($everyones + $unblocked + [$private->getKey() => 'Just me'], $seen($private));

        // A field no member may open or close follows its own default whatever the rows say, as ShowProfile does.
        $profile->update(['is_edit_public_flag' => false, 'default_visibility' => Visibility::Private]);
        $this->assertSame([], $seen($stranger));
        $this->assertSame($everyones, $seen($open));
    }

    public function test_self_introduction_column_does_not_scale_queries_with_result_count(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $viewer = Member::factory()->create();
        $profile = $this->selfIntroProfile();
        foreach (range(1, 8) as $i) {
            $this->memberWithIntro($profile, "Intro {$i}", Visibility::Members);
        }

        // Outside the count: the first request writes last_login_at and fills the caches.
        $this->actingAs($viewer)->get('/member/search')->assertOk();
        $queries = $this->countApplicationQueries(fn () => $this->get('/member/search')->assertOk());

        // Bounded just above the steady state, so a per-row read (which would reach 18) trips this
        // instead of hiding.
        $this->assertLessThan(12, $queries, "member search ran {$queries} queries — the self-introduction is likely resolving per row");
    }

    public function test_an_age_is_found_only_by_those_who_may_see_it(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        [$friend, $stranger] = Member::factory()->count(2)->create()->all();
        $birthday = $this->birthdayProfile();
        [$web, $open, $forFriends, $private, $blocking] = array_map(
            fn (Visibility $visibility): Member => $this->memberWithBirthday($birthday, self::AGED_30, $visibility),
            [Visibility::Open, Visibility::Members, Visibility::Friends, Visibility::Private, Visibility::Members],
        );
        // Not a visibility, so private and never Open (0), which the text would be as a number.
        $malformed = $this->memberWithBirthday($birthday, self::AGED_30);
        DB::table('member_preferences')->insert([
            'member_id' => $malformed->getKey(), 'key' => 'age_visibility', 'value' => 'foo',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([$forFriends, $private, $malformed] as $owner) {
            $this->makeFriends($owner, $friend);
        }
        $this->block($blocking, $stranger);
        $found = fn (Member $viewer): array => $this->ids($this->search($viewer, age: self::THIRTIES));

        // An age open to the web says nothing while the site does not allow that, as in VisibleAge.
        $this->assertEqualsCanonicalizing([$open->getKey()], $found($stranger));
        $this->assertEqualsCanonicalizing([$open->getKey(), $forFriends->getKey(), $blocking->getKey()], $found($friend));
        $this->assertEqualsCanonicalizing([$open->getKey(), $private->getKey(), $blocking->getKey()], $found($private));

        $this->setSnsSetting(SnsSettingKey::AllowWebPublicAge, true);
        $this->assertEqualsCanonicalizing([$web->getKey(), $open->getKey()], $found($stranger));
    }

    public function test_an_age_is_reckoned_to_the_day(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $viewer = Member::factory()->create();
        $birthday = $this->birthdayProfile();
        $born = [];
        foreach (['2005-06-25', '2005-06-26', '2006-06-25', '2006-06-26', '2030-01-01'] as $date) {
            $born[$date] = $this->memberWithBirthday($birthday, $date, Visibility::Members)->getKey();
        }

        // From who turns 21 tomorrow to who turned 20 today.
        $this->assertEqualsCanonicalizing([$born['2005-06-26'], $born['2006-06-25']], $this->ids($this->search($viewer, age: ['min' => '20', 'max' => '20'])));
        // Whoever is not born yet has no age.
        $this->assertEqualsCanonicalizing(array_values(array_diff($born, [$born['2030-01-01']])), $this->ids($this->search($viewer, age: ['max' => '100'])));
    }

    public function test_an_age_the_site_does_not_offer_finds_nobody(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $viewer = Member::factory()->create();
        $this->assertSame([], $this->ids($this->search($viewer, age: self::THIRTIES)));

        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date', 'is_disp_search' => false]);
        $this->memberWithBirthday($birthday, self::AGED_30, Visibility::Members);
        $this->assertSame([], $this->ids($this->search($viewer, age: self::THIRTIES)));
    }

    /** Rows brought from OpenPNE 3; the profile page shows a field to the audience of its first row. */
    public function test_the_first_of_several_rows_decides_who_finds_a_field(): void
    {
        $viewer = Member::factory()->create();
        $town = Profile::factory()->create(['form_type' => 'input', 'is_edit_public_flag' => true, 'default_visibility' => Visibility::Members, 'is_disp_search' => true]);
        $rows = function (?Visibility $first, ?Visibility $second) use ($town): Member {
            $member = $this->memberWithValue($town, 'Kyoto', ['visibility' => $first]);
            MemberProfile::factory()->create(['member_id' => $member->getKey(), 'profile_id' => $town->getKey(), 'value' => 'Nara', 'visibility' => $second]);

            return $member;
        };
        $hidden = $rows(Visibility::Private, Visibility::Members);
        $shown = $rows(Visibility::Members, Visibility::Private);
        $default = $rows(null, Visibility::Private);

        foreach (['Kyoto', 'Nara'] as $text) {
            $found = $this->ids($this->search($viewer, profile: [$town->getKey() => $text]));
            $this->assertEqualsCanonicalizing([$shown->getKey(), $default->getKey()], $found);
            $this->assertSame([$hidden->getKey()], array_values(array_diff($this->ids($this->search($hidden, profile: [$town->getKey() => $text])), $found)));
        }
    }

    public function test_the_first_of_several_rows_decides_the_birthday_found(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $viewer = Member::factory()->create();
        $birthday = $this->birthdayProfile();
        $birthday->update(['is_edit_public_flag' => true]);
        $owner = $this->memberWithBirthday($birthday, self::AGED_30, Visibility::Members);
        MemberProfile::query()->where('member_id', $owner->getKey())->update(['visibility' => Visibility::Private]);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(), 'profile_id' => $birthday->getKey(),
            'value_datetime' => '1950-01-02 00:00:00', 'visibility' => Visibility::Members,
        ]);

        $january = [$birthday->getKey() => ['from_month' => '1', 'from_day' => '1', 'to_month' => '1', 'to_day' => '31']];
        $this->assertSame([], $this->ids($this->search($viewer, monthday: $january)));
        $this->assertSame([], $this->ids($this->search($viewer, age: ['min' => '70', 'max' => '80'])));
        $this->assertSame([$owner->getKey()], $this->ids($this->search($viewer, age: ['min' => '25', 'max' => '35'])));
    }

    public function test_the_first_of_several_rows_decides_who_reads_a_self_introduction(): void
    {
        $viewer = Member::factory()->create();
        $profile = $this->selfIntroProfile();
        $hidden = $this->memberWithIntro($profile, 'Kept private.', Visibility::Private);
        $shown = $this->memberWithIntro($profile, 'The first.');
        foreach ([$hidden, $shown] as $member) {
            MemberProfile::factory()->create(['member_id' => $member->getKey(), 'profile_id' => $profile->getKey(), 'value' => 'The second.', 'visibility' => Visibility::Members]);
        }

        $this->assertSame([$shown->getKey() => 'The first.'], $this->visibleIntros($viewer, $hidden, $shown));
    }

    /** Without statistics, which no site has, SQLite is easily led to walk every member's rows for each row found. */
    public function test_the_first_row_is_looked_up_among_the_members_own_rows(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The plan read here is SQLite\'s.');
        }

        $field = $this->selfIntroProfile();
        $audience = MemberProfile::query()->whereRaw(FieldRows::audience($field).' <= 1');
        $first = MemberProfile::query();
        FieldRows::firstOnly($first);

        foreach ([$audience, $first] as $query) {
            $plan = implode("\n", array_column(DB::select('EXPLAIN QUERY PLAN '.$query->toRawSql()), 'detail'));
            // SQLite before 3.36 names the table as well.
            $this->assertMatchesRegularExpression('/SEARCH (?:TABLE \w+ AS )?opening USING .*\(member_id=\?\)/', $plan);
        }
    }

    private function selfIntroProfile(): Profile
    {
        return Profile::factory()->preset('self_introduction')->create(['form_type' => 'textarea']);
    }

    private function birthdayProfile(): Profile
    {
        return Profile::factory()->preset('birthday')->create(['form_type' => 'date']);
    }

    /** @param  array<string, mixed>  $row */
    private function fill(Member $member, Profile $profile, array $row): Member
    {
        MemberProfile::factory()->create(['member_id' => $member->getKey(), 'profile_id' => $profile->getKey(), ...$row]);

        return $member;
    }

    /** @param  array<string, mixed>  $extra */
    private function memberWithValue(Profile $profile, string $value, array $extra = []): Member
    {
        return $this->fill(Member::factory()->create(), $profile, ['value' => $value, ...$extra]);
    }

    private function memberWithIntro(Profile $profile, string $text, Visibility $visibility = Visibility::Members): Member
    {
        return $this->memberWithValue($profile, $text, ['visibility' => $visibility]);
    }

    private function memberWithBirthday(Profile $birthday, string $date, ?Visibility $ageVisibility = null): Member
    {
        $member = $this->memberWithValue($birthday, '', ['value_datetime' => $date.' 00:00:00']);
        if ($ageVisibility !== null) {
            $member->setPreference(PreferenceKey::AgeVisibility, $ageVisibility);
        }

        return $member;
    }

    private function block(Member $blocker, Member $blocked): void
    {
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $blocked->getKey(), 'created_at' => now()]);
    }

    /** @return array<int, string> */
    private function visibleIntros(Member $viewer, Member ...$members): array
    {
        return app(VisibleSelfIntroductions::class)($viewer, array_map(fn (Member $m): int => $m->getKey(), $members));
    }

    /**
     * @param  array<int|string, mixed>  $profile
     * @param  array<int|string, mixed>  $date
     * @param  array<int|string, mixed>  $monthday
     * @param  array<string, mixed>  $age
     * @return LengthAwarePaginator<int, Member>
     */
    private function search(Member $viewer, string $name = '', array $profile = [], array $date = [], array $monthday = [], array $age = []): LengthAwarePaginator
    {
        return app(SearchMembers::class)($viewer, $name, $profile, $date, $monthday, $age);
    }

    /**
     * @param  LengthAwarePaginator<int, Member>  $paginator
     * @return list<int>
     */
    private function ids(LengthAwarePaginator $paginator): array
    {
        return collect($paginator->items())->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function makeFriends(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }
}
