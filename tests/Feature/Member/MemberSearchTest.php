<?php

namespace Tests\Feature\Member;

use App\Features\Member\Queries\SearchMembers;
use App\Features\Member\Queries\VisibleSelfIntroductions;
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

    public function test_search_requires_login(): void
    {
        $this->get('/member/search')->assertRedirect('/login');
    }

    public function test_classic_search_renders_results(): void
    {
        $viewer = Member::factory()->create();
        Member::factory()->create(['name' => 'Findable Alice']);

        $this->actingAs($viewer)->get('/member/search')
            ->assertOk()
            ->assertSee('page_member_search')
            ->assertSee('Findable Alice');
    }

    public function test_classic_results_add_a_self_introduction_row_only_when_one_is_visible(): void
    {
        $viewer = Member::factory()->create();
        $this->memberWithIntro($this->selfIntroProfile(), 'Runner and cook.')->update(['name' => 'Zula Alice']);
        Member::factory()->create(['name' => 'Zula Bob']);

        $response = $this->actingAs($viewer)->get('/member/search?name=Zula')->assertOk();

        $response->assertSee('Runner and cook.');
        // _partsSearchResultList.php sizes the photo cell by the row count, so the member with a
        // visible self-introduction spans one row more than the one without.
        $this->assertSame(1, substr_count((string) $response->getContent(), '<td rowspan="3" class="photo">'));
        $this->assertSame(1, substr_count((string) $response->getContent(), '<td rowspan="2" class="photo">'));
    }

    public function test_classic_results_close_each_band_with_the_last_login_by_day(): void
    {
        $this->travelTo(today()->setTime(12, 0)); // away from midnight, so the fixtures and the request share a day
        $viewer = Member::factory()->create();
        // Newest member first, so the bands come out in this order.
        Member::factory()->create(['name' => 'Zula Never']);
        Member::factory()->create(['name' => 'Zula Week', 'last_login_at' => now()->subDays(7)]);
        Member::factory()->create(['name' => 'Zula Yesterday', 'last_login_at' => now()->subDay()->endOfDay()]);
        Member::factory()->create(['name' => 'Zula Today', 'last_login_at' => now()->startOfDay()]);

        $response = $this->actingAs($viewer)->get('/member/search?name=Zula')->assertOk();

        $response->assertSeeInOrder(['Zula Today', 'Today', 'Zula Yesterday', 'Yesterday', 'Zula Week', '7 days ago', 'Zula Never', 'Not logged in yet']);
        $this->assertSame(4, substr_count((string) $response->getContent(), '<th>Last login</th>'));
    }

    public function test_classic_results_show_no_last_login_row_for_an_ai_account(): void
    {
        $viewer = Member::factory()->create();
        Member::factory()->aiAccount()->create(['name' => 'Zula Bot']);

        $response = $this->actingAs($viewer)->get('/member/search?name=Zula')->assertOk();

        $response->assertSee('Zula Bot')->assertDontSee('Last login')->assertDontSee('Not logged in yet');
    }

    public function test_modern_search_carries_the_last_login_by_day_and_none_for_an_ai_account(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $this->travelTo(today()->setTime(12, 0));
        $viewer = Member::factory()->create(['created_at' => now()->subMinute()]);
        $human = Member::factory()->create(['name' => 'Zula Human', 'last_login_at' => now()->subDays(3)->setTime(23, 59)]);
        $bot = Member::factory()->aiAccount($viewer)->create(['name' => 'Zula Bot']);

        $this->actingAs($viewer)->get('/member/search?name=Zula')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/search')
                ->where('members.meta.total', 2)
                ->where('members.data.0.id', $bot->getKey())
                ->where('members.data.0.lastLogin', null)
                ->where('members.data.1.id', $human->getKey())
                ->where('members.data.1.lastLogin', '3 days ago'));
    }

    public function test_classic_results_hide_a_self_introduction_above_the_viewers_clearance(): void
    {
        $viewer = Member::factory()->create();
        $this->memberWithIntro($this->selfIntroProfile(), 'Friends only.', Visibility::Friends)
            ->update(['name' => 'Zula Carol']);

        $this->actingAs($viewer)->get('/member/search?name=Zula')
            ->assertOk()
            ->assertSee('Zula Carol')
            ->assertDontSee('Friends only.');
    }

    public function test_modern_search_renders(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $viewer = Member::factory()->create();
        Member::factory()->create();

        $this->actingAs($viewer)->get('/member/search')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/search')
                ->has('members.data')
                ->has('profiles'));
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

    public function test_classic_age_inputs_render_only_when_the_birthday_field_is_searchable(): void
    {
        $viewer = Member::factory()->create();

        // No birthday field on the site → the age criterion is not offered.
        $this->actingAs($viewer)->get('/member/search')->assertDontSee('age_min');

        $birthday = $this->birthdayProfile();
        $this->actingAs($viewer)->get('/member/search')->assertSee('age_min');

        $birthday->update(['is_disp_search' => false]);
        $this->actingAs($viewer)->get('/member/search')->assertDontSee('age_min');
    }

    public function test_modern_search_exposes_the_age_gate(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)->get('/member/search')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('showAge', false));

        $birthday = $this->birthdayProfile();

        $this->actingAs($viewer)->get('/member/search')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('showAge', true));

        $birthday->update(['is_disp_search' => false]);

        $this->actingAs($viewer)->get('/member/search')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('showAge', false));
    }

    public function test_a_stale_age_query_is_discarded_when_the_criterion_is_not_offered(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $viewer = Member::factory()->create();
        Member::factory()->count(2)->create();

        $this->actingAs($viewer)->get('/member/search?age[min]=20&age[max]=30')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('showAge', false)
                ->where('criteria.age', [])
                ->where('members.meta.total', 3));
    }

    public function test_name_keyword_filters(): void
    {
        $viewer = Member::factory()->create(['name' => 'Viewer']);
        $alice = Member::factory()->create(['name' => 'Alice Photographer']);
        Member::factory()->create(['name' => 'Bob Cook']);

        $ids = $this->ids($this->search($viewer, name: 'Photographer'));
        $this->assertSame([$alice->getKey()], $ids);
    }

    public function test_input_partial_match(): void
    {
        $viewer = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input']);
        $match = $this->memberWithValue($profile, 'I love photography');
        $this->memberWithValue($profile, 'Cooking enthusiast');

        $this->assertSame([$match->getKey()], $this->ids($this->search($viewer, profile: [$profile->getKey() => 'photo'])));
    }

    public function test_preset_select_matches_the_choice_key(): void
    {
        $viewer = Member::factory()->create();
        $sex = Profile::factory()->preset('sex')->create(['form_type' => 'select']);
        $female = $this->memberWithValue($sex, 'Female');
        $this->memberWithValue($sex, 'Man');

        $this->assertSame([$female->getKey()], $this->ids($this->search($viewer, profile: [$sex->getKey() => 'Female'])));
    }

    public function test_custom_select_matches_the_option_id(): void
    {
        $viewer = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $red = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $blue = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $match = $this->memberWithOption($profile, $red);
        $this->memberWithOption($profile, $blue);

        $this->assertSame([$match->getKey()], $this->ids($this->search($viewer, profile: [$profile->getKey() => (string) $red->getKey()])));
    }

    public function test_checkbox_matches_any_chosen_option(): void
    {
        $viewer = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'checkbox']);
        $a = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $b = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $match = $this->memberWithOption($profile, $a);
        $this->memberWithOption($profile, $b);

        $this->assertSame([$match->getKey()], $this->ids($this->search($viewer, profile: [$profile->getKey() => [(string) $a->getKey()]])));
    }

    public function test_birthday_is_searched_by_month_day(): void
    {
        $viewer = Member::factory()->create();
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date']);
        $match = $this->memberWithValue($birthday, '', ['value_datetime' => '1990-05-03 00:00:00']);
        $this->memberWithValue($birthday, '', ['value_datetime' => '1975-01-01 00:00:00']);

        // May 1 – May 31, any year.
        $hits = $this->ids($this->search($viewer, monthday: [$birthday->getKey() => ['from_month' => '5', 'from_day' => '1', 'to_month' => '5', 'to_day' => '31']]));
        $this->assertSame([$match->getKey()], $hits);
    }

    public function test_birthday_month_day_search_wraps_the_year_boundary(): void
    {
        $viewer = Member::factory()->create();
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date']);
        $dec = $this->memberWithValue($birthday, '', ['value_datetime' => '1990-12-20 00:00:00']);
        $jan = $this->memberWithValue($birthday, '', ['value_datetime' => '1985-01-10 00:00:00']);
        $jun = $this->memberWithValue($birthday, '', ['value_datetime' => '1990-06-15 00:00:00']);

        // Dec 1 – Jan 31 wraps the year boundary.
        $hits = $this->ids($this->search($viewer, monthday: [$birthday->getKey() => ['from_month' => '12', 'from_day' => '1', 'to_month' => '1', 'to_day' => '31']]));
        $this->assertContains($dec->getKey(), $hits);
        $this->assertContains($jan->getKey(), $hits);
        $this->assertNotContains($jun->getKey(), $hits);
    }

    public function test_birthday_year_cannot_be_searched(): void
    {
        // A date range on the birthday is ignored, so the birth year cannot be probed.
        $viewer = Member::factory()->create();
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date']);
        $young = $this->memberWithValue($birthday, '', ['value_datetime' => '2000-05-03 00:00:00']);
        $old = $this->memberWithValue($birthday, '', ['value_datetime' => '1960-05-03 00:00:00']);

        $hits = $this->ids($this->search($viewer, date: [$birthday->getKey() => ['from' => '2000-01-01', 'to' => '2000-12-31']]));
        $this->assertContains($young->getKey(), $hits);
        $this->assertContains($old->getKey(), $hits);
    }

    public function test_invalid_month_day_bound_is_ignored(): void
    {
        $viewer = Member::factory()->create();
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date']);
        $member = $this->memberWithValue($birthday, '', ['value_datetime' => '1990-05-03 00:00:00']);

        // 2/31 is not a real date, so the bound is dropped (here both bounds invalid → no criterion).
        $hits = $this->ids($this->search($viewer, monthday: [$birthday->getKey() => ['from_month' => '2', 'from_day' => '31', 'to_month' => '2', 'to_day' => '31']]));
        $this->assertContains($member->getKey(), $hits);
    }

    public function test_custom_date_range_matches_value(): void
    {
        $viewer = Member::factory()->create();
        $profile = Profile::factory()->create(['name' => 'anniversary', 'form_type' => 'date']);
        $match = $this->memberWithValue($profile, '2010-06-15');
        $this->memberWithValue($profile, '1999-01-01');

        $hits = $this->ids($this->search($viewer, date: [$profile->getKey() => ['from' => '2010-01-01', 'to' => '2010-12-31']]));
        $this->assertSame([$match->getKey()], $hits);
    }

    public function test_country_matches_the_code(): void
    {
        $viewer = Member::factory()->create();
        $profile = Profile::factory()->preset('country')->create(['form_type' => 'country_select']);
        $match = $this->memberWithValue($profile, 'JP');
        $this->memberWithValue($profile, 'US');

        $this->assertSame([$match->getKey()], $this->ids($this->search($viewer, profile: [$profile->getKey() => 'JP'])));
    }

    public function test_private_value_is_not_matched_for_a_non_owner_but_is_for_the_owner(): void
    {
        $viewer = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_edit_public_flag' => true]);
        $owner = $this->memberWithValue($profile, 'secret-hobby', ['visibility' => Visibility::Private]);

        $this->assertNotContains($owner->getKey(), $this->ids($this->search($viewer, profile: [$profile->getKey() => 'secret'])));
        $this->assertContains($owner->getKey(), $this->ids($this->search($owner, profile: [$profile->getKey() => 'secret'])));
    }

    public function test_friends_only_value_is_matched_only_for_a_friend(): void
    {
        $stranger = Member::factory()->create();
        $friend = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_edit_public_flag' => true]);
        $owner = $this->memberWithValue($profile, 'mutual-interest', ['visibility' => Visibility::Friends]);
        $this->makeFriends($owner, $friend);

        $this->assertNotContains($owner->getKey(), $this->ids($this->search($stranger, profile: [$profile->getKey() => 'mutual'])));
        $this->assertContains($owner->getKey(), $this->ids($this->search($friend, profile: [$profile->getKey() => 'mutual'])));
    }

    public function test_members_visible_value_is_matched_for_any_logged_in_member(): void
    {
        $viewer = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_edit_public_flag' => true]);
        $owner = $this->memberWithValue($profile, 'open-bio', ['visibility' => Visibility::Members]);

        $this->assertContains($owner->getKey(), $this->ids($this->search($viewer, profile: [$profile->getKey() => 'open-bio'])));
    }

    public function test_an_owner_who_blocks_the_viewer_is_excluded(): void
    {
        $viewer = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input']);
        $owner = $this->memberWithValue($profile, 'blocked-value');
        DB::table('member_blocks')->insert(['blocker_id' => $owner->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);

        $this->assertNotContains($owner->getKey(), $this->ids($this->search($viewer, profile: [$profile->getKey() => 'blocked'])));
    }

    public function test_a_forcibly_private_field_is_hidden_from_the_search_form(): void
    {
        $forced = Profile::factory()->create(['default_visibility' => Visibility::Private, 'is_edit_public_flag' => false, 'is_disp_search' => true]);
        $normal = Profile::factory()->create(['is_disp_search' => true]);

        $names = app(SearchMembers::class)->searchableProfiles()->pluck('id')->all();
        $this->assertNotContains($forced->getKey(), $names);
        $this->assertContains($normal->getKey(), $names);
    }

    public function test_members_visible_self_introduction_is_returned_to_any_logged_in_member(): void
    {
        $viewer = Member::factory()->create();
        $owner = $this->memberWithIntro($this->selfIntroProfile(), 'Hello there', Visibility::Members);

        $this->assertSame([$owner->getKey() => 'Hello there'], $this->visibleIntros($viewer, $owner));
    }

    public function test_friends_only_self_introduction_is_returned_only_to_a_friend(): void
    {
        $profile = $this->selfIntroProfile();
        $owner = $this->memberWithIntro($profile, 'Friends only', Visibility::Friends);
        $friend = Member::factory()->create();
        $stranger = Member::factory()->create();
        $this->makeFriends($owner, $friend);

        $this->assertSame([$owner->getKey() => 'Friends only'], $this->visibleIntros($friend, $owner));
        $this->assertSame([], $this->visibleIntros($stranger, $owner));
    }

    public function test_private_self_introduction_is_returned_only_to_the_owner(): void
    {
        $owner = $this->memberWithIntro($this->selfIntroProfile(), 'Just me', Visibility::Private);
        $other = Member::factory()->create();

        $this->assertSame([$owner->getKey() => 'Just me'], $this->visibleIntros($owner, $owner));
        $this->assertSame([], $this->visibleIntros($other, $owner));
    }

    public function test_self_introduction_uses_the_field_default_when_not_per_value_editable(): void
    {
        // Field forced Private and not member-editable: the per-row visibility flag is ignored, so even a
        // Members-flagged value stays hidden from a non-owner — mirrors ShowProfile's effective visibility.
        $profile = Profile::factory()->preset('self_introduction')->create([
            'form_type' => 'textarea', 'is_edit_public_flag' => false, 'default_visibility' => Visibility::Private,
        ]);
        $owner = $this->memberWithIntro($profile, 'Forced private', Visibility::Members);
        $viewer = Member::factory()->create();

        $this->assertSame([], $this->visibleIntros($viewer, $owner));
        $this->assertSame([$owner->getKey() => 'Forced private'], $this->visibleIntros($owner, $owner));
    }

    public function test_self_introduction_of_a_blocking_owner_is_hidden(): void
    {
        $viewer = Member::factory()->create();
        $owner = $this->memberWithIntro($this->selfIntroProfile(), 'Blocked', Visibility::Members);
        DB::table('member_blocks')->insert(['blocker_id' => $owner->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);

        $this->assertSame([], $this->visibleIntros($viewer, $owner));
    }

    public function test_self_introduction_is_absent_when_the_field_is_not_registered(): void
    {
        // No op_preset_self_introduction profile → fail-closed to empty, not an error.
        $viewer = Member::factory()->create();
        $owner = Member::factory()->create();

        $this->assertSame([], $this->visibleIntros($viewer, $owner));
    }

    public function test_an_empty_self_introduction_is_absent(): void
    {
        $viewer = Member::factory()->create();
        $owner = $this->memberWithIntro($this->selfIntroProfile(), '', Visibility::Members);

        $this->assertSame([], $this->visibleIntros($viewer, $owner));
    }

    public function test_modern_search_carries_the_visible_self_introduction(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $viewer = Member::factory()->create(['created_at' => now()->subMinute()]); // older, so the owner sorts first
        $owner = $this->memberWithIntro($this->selfIntroProfile(), 'Nice to meet you', Visibility::Members);

        $this->actingAs($viewer)->get('/member/search')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/search')
                ->where('members.data.0.id', $owner->getKey())
                ->where('members.data.0.selfIntroduction', 'Nice to meet you'));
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

    private function selfIntroProfile(): Profile
    {
        return Profile::factory()->preset('self_introduction')->create(['form_type' => 'textarea']);
    }

    private function memberWithIntro(Profile $profile, string $text, Visibility $visibility = Visibility::Members): Member
    {
        $member = Member::factory()->create();
        MemberProfile::factory()->create([
            'member_id' => $member->getKey(),
            'profile_id' => $profile->getKey(),
            'value' => $text,
            'visibility' => $visibility,
        ]);

        return $member;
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

    /** @param array<string, mixed> $extra */
    private function memberWithValue(Profile $profile, string $value, array $extra = []): Member
    {
        $member = Member::factory()->create();
        MemberProfile::factory()->create(array_merge([
            'member_id' => $member->getKey(),
            'profile_id' => $profile->getKey(),
            'value' => $value,
        ], $extra));

        return $member;
    }

    private function memberWithOption(Profile $profile, ProfileOption $option): Member
    {
        $member = Member::factory()->create();
        MemberProfile::factory()->create([
            'member_id' => $member->getKey(),
            'profile_id' => $profile->getKey(),
            'profile_option_id' => $option->getKey(),
            'value' => '',
        ]);

        return $member;
    }

    private function makeFriends(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }

    public function test_age_search_matches_a_members_visible_age(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $viewer = Member::factory()->create();
        $birthday = $this->birthdayProfile();
        $owner = $this->memberAged30($birthday, Visibility::Members);

        $this->assertContains($owner->getKey(), $this->ids($this->search($viewer, age: ['min' => '25', 'max' => '35'])));
    }

    public function test_age_search_hides_a_private_age_from_a_non_owner_but_not_the_owner(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $birthday = $this->birthdayProfile();
        $owner = $this->memberAged30($birthday, Visibility::Private);
        $other = Member::factory()->create();

        $this->assertNotContains($owner->getKey(), $this->ids($this->search($other, age: ['min' => '25', 'max' => '35'])));
        $this->assertContains($owner->getKey(), $this->ids($this->search($owner, age: ['min' => '25', 'max' => '35'])));
    }

    public function test_age_search_matches_a_friends_age_only_for_a_friend(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $birthday = $this->birthdayProfile();
        $owner = $this->memberAged30($birthday, Visibility::Friends);
        $friend = Member::factory()->create();
        $stranger = Member::factory()->create();
        $this->makeFriends($owner, $friend);

        $this->assertContains($owner->getKey(), $this->ids($this->search($friend, age: ['min' => '25', 'max' => '35'])));
        $this->assertNotContains($owner->getKey(), $this->ids($this->search($stranger, age: ['min' => '25', 'max' => '35'])));
    }

    public function test_age_search_matches_an_open_age_only_when_web_public_is_enabled(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $viewer = Member::factory()->create();
        $birthday = $this->birthdayProfile();
        $owner = $this->memberAged30($birthday, Visibility::Open);

        // Default: web-public age off, so an Open age conveys nothing (matches VisibleAge).
        $this->assertNotContains($owner->getKey(), $this->ids($this->search($viewer, age: ['min' => '25', 'max' => '35'])));

        $this->setSnsSetting(SnsSettingKey::AllowWebPublicAge, true);
        $this->assertContains($owner->getKey(), $this->ids($this->search($viewer, age: ['min' => '25', 'max' => '35'])));
    }

    public function test_age_search_treats_a_malformed_visibility_as_private(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $this->setSnsSetting(SnsSettingKey::AllowWebPublicAge, true); // even with web-public on
        $viewer = Member::factory()->create();
        $birthday = $this->birthdayProfile();
        $owner = $this->memberAged30($birthday); // no preference set
        DB::table('member_preferences')->insert([
            'member_id' => $owner->getKey(), 'key' => 'age_visibility', 'value' => 'foo',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // 'foo' is not a valid visibility → fail-closed to Private, never to Open(0).
        $this->assertNotContains($owner->getKey(), $this->ids($this->search($viewer, age: ['min' => '25', 'max' => '35'])));
    }

    public function test_age_search_window_boundary_is_off_by_one_correct(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $viewer = Member::factory()->create();
        $birthday = $this->birthdayProfile();
        $exactly20 = $this->memberWithBirthday($birthday, '2006-06-25', Visibility::Members); // turns 20 today
        $stillNineteen = $this->memberWithBirthday($birthday, '2006-06-26', Visibility::Members); // birthday tomorrow

        $hits = $this->ids($this->search($viewer, age: ['min' => '20', 'max' => '20']));
        $this->assertContains($exactly20->getKey(), $hits);
        $this->assertNotContains($stillNineteen->getKey(), $hits);
    }

    public function test_age_search_excludes_future_birthdays(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $viewer = Member::factory()->create();
        $birthday = $this->birthdayProfile();
        $future = $this->memberWithBirthday($birthday, '2030-01-01', Visibility::Members); // negative age

        $this->assertNotContains($future->getKey(), $this->ids($this->search($viewer, age: ['max' => '100'])));
    }

    public function test_age_search_excludes_a_blocking_owner(): void
    {
        $this->travelTo(Carbon::parse('2026-06-25'));
        $viewer = Member::factory()->create();
        $birthday = $this->birthdayProfile();
        $owner = $this->memberAged30($birthday, Visibility::Members);
        DB::table('member_blocks')->insert(['blocker_id' => $owner->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);

        $this->assertNotContains($owner->getKey(), $this->ids($this->search($viewer, age: ['min' => '25', 'max' => '35'])));
    }

    public function test_age_search_with_no_birthday_field_returns_nothing(): void
    {
        // No op_preset_birthday profile exists, but the user asked for an age range → no matches
        // (must not fall through to a full member list).
        $viewer = Member::factory()->create();
        Member::factory()->count(3)->create();

        $this->assertSame([], $this->ids($this->search($viewer, age: ['min' => '20', 'max' => '30'])));
    }

    public function test_age_search_with_an_unsearchable_birthday_field_returns_nothing(): void
    {
        // The admin marked the birthday not searchable → the age criterion is not offered, so a
        // hand-crafted age query matches nothing (like the missing-field case above).
        $this->travelTo(Carbon::parse('2026-06-25'));
        $viewer = Member::factory()->create();
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date', 'is_disp_search' => false]);
        $this->memberWithBirthday($birthday, '1996-05-03', Visibility::Members);

        $this->assertSame([], $this->ids($this->search($viewer, age: ['min' => '25', 'max' => '35'])));
    }

    private function birthdayProfile(): Profile
    {
        return Profile::factory()->preset('birthday')->create(['form_type' => 'date']);
    }

    private function memberWithBirthday(Profile $birthday, string $date, ?Visibility $ageVisibility = null): Member
    {
        $member = Member::factory()->create();
        MemberProfile::factory()->create([
            'member_id' => $member->getKey(), 'profile_id' => $birthday->getKey(),
            'value' => '', 'value_datetime' => $date.' 00:00:00',
        ]);
        if ($ageVisibility !== null) {
            $member->setPreference(PreferenceKey::AgeVisibility, $ageVisibility);
        }

        return $member;
    }

    /** A member who is 30 on the frozen 2026-06-25 (born 1996-05-03, birthday already passed). */
    private function memberAged30(Profile $birthday, ?Visibility $ageVisibility = null): Member
    {
        return $this->memberWithBirthday($birthday, '1996-05-03', $ageVisibility);
    }
}
