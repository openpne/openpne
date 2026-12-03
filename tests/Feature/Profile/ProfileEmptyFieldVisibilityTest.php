<?php

namespace Tests\Feature\Profile;

use App\Features\Member\Queries\SearchMembers;
use App\Features\Member\Queries\VisibleSelfIntroductions;
use App\Features\Profile\Queries\ShowProfile;
use App\Features\Profile\Queries\VisibleBirthday;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Models\ProfileOption;
use App\Models\RegistrationToken;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileEmptyFieldVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
    }

    /** @return array<string, array{string, ?string, string|list<string>|null, string|list<string>}> */
    public static function emptyFields(): array
    {
        return [
            'input' => ['input', null, '', ''],
            'custom select' => ['select', null, '', ''],
            'checkbox with nothing ticked' => ['checkbox', null, null, []],
            'birthday' => ['date', 'birthday', '', ''],
            'custom date' => ['date', null, '', ''],
        ];
    }

    /** @param string|list<string>|null $posted null leaves the key out, as a browser does for an unticked checkbox */
    #[DataProvider('emptyFields')]
    public function test_an_empty_field_keeps_the_chosen_visibility_and_the_editor_reopens_at_it(string $formType, ?string $preset, string|array|null $posted, string|array $reopened): void
    {
        $member = Member::factory()->create();
        $factory = $preset === null ? Profile::factory() : Profile::factory()->preset($preset);
        $profile = $factory->create(['form_type' => $formType]);
        ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => $posted === null ? [] : [$profile->getKey() => $posted],
            'visibility' => [$profile->getKey() => (string) Visibility::Private->value],
        ])->assertSessionHasNoErrors();

        $row = MemberProfile::query()->where('profile_id', $profile->getKey())->sole();
        $this->assertSame(Visibility::Private, $row->visibility);
        $this->assertNull($row->profile_option_id);
        $this->assertNull($row->value);
        $this->assertNull($row->value_datetime);

        $this->actingAs($member)->get('/member/edit/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.fields.0.visibility', Visibility::Private->value)
                ->where('form.fields.0.value', $reopened));
    }

    public function test_ticking_a_checkbox_again_replaces_the_row_without_a_choice(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'checkbox']);
        $a = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $b = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);

        $this->save($member, $profile, [(string) $a->getKey(), (string) $b->getKey()], Visibility::Friends);
        $this->save($member, $profile, [], Visibility::Private);
        $this->assertSame([[null, Visibility::Private]], $this->rows($profile));

        $this->save($member, $profile, [(string) $b->getKey()], Visibility::Friends);
        $this->assertSame([[$b->getKey(), Visibility::Friends]], $this->rows($profile));
    }

    public function test_a_field_without_a_member_chosen_visibility_stores_nothing_when_empty(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_edit_public_flag' => false]);

        $this->save($member, $profile, '', Visibility::Private);

        $this->assertDatabaseMissing('member_profiles', ['profile_id' => $profile->getKey()]);
    }

    public function test_a_row_with_only_the_visibility_shows_nothing_and_matches_no_search(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $web = ['is_public_web' => true];
        $input = Profile::factory()->create(['form_type' => 'input'] + $web);
        $checkbox = Profile::factory()->create(['form_type' => 'checkbox'] + $web);
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date'] + $web);
        $anniversary = Profile::factory()->create(['form_type' => 'date'] + $web);
        $intro = Profile::factory()->preset('self_introduction')->create(['form_type' => 'textarea'] + $web);
        $open = (string) Visibility::Open->value;

        $this->actingAs($owner)->post('/member/edit/profile', [
            'name' => $owner->name,
            'profile' => [$input->getKey() => '', $birthday->getKey() => '', $anniversary->getKey() => '', $intro->getKey() => ''],
            'visibility' => array_fill_keys([$input->getKey(), $checkbox->getKey(), $birthday->getKey(), $anniversary->getKey(), $intro->getKey()], $open),
        ])->assertSessionHasNoErrors();
        $this->assertSame(5, MemberProfile::query()->where('member_id', $owner->getKey())->count());

        $this->assertSame([], app(ShowProfile::class)(null, $owner, 'ja_JP')->all());
        $this->assertSame([], app(ShowProfile::class)($owner, $owner, 'ja_JP')->all());
        $this->assertNull(app(VisibleBirthday::class)(null, $owner));
        $this->assertSame([], app(VisibleSelfIntroductions::class)($viewer, [$owner->getKey()]));

        // A stored '' would sort below the bound and match.
        $found = app(SearchMembers::class)($viewer, '', [], [$anniversary->getKey() => ['to' => '2030-01-01']]);
        $this->assertNotContains($owner->getKey(), $found->pluck('id')->all());
    }

    public function test_registration_keeps_the_visibility_of_a_field_left_empty(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'input']);
        $raw = Str::random(40);
        RegistrationToken::create(['email' => 'newcomer@example.com', 'token' => hash('sha256', $raw), 'created_at' => now()]);

        $this->post("/register/{$raw}", [
            'name' => 'Newcomer',
            'password' => 'sufficiently-long-pw',
            'password_confirmation' => 'sufficiently-long-pw',
            'profile' => [$profile->getKey() => ''],
            'visibility' => [$profile->getKey() => (string) Visibility::Private->value],
        ])->assertSessionHasNoErrors();

        $row = MemberProfile::query()->where('profile_id', $profile->getKey())->sole();
        $this->assertNull($row->value);
        $this->assertSame(Visibility::Private, $row->visibility);
    }

    /** @param string|list<string> $value */
    private function save(Member $member, Profile $profile, string|array $value, Visibility $visibility): void
    {
        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => $value],
            'visibility' => [$profile->getKey() => (string) $visibility->value],
        ])->assertSessionHasNoErrors();
    }

    /** @return list<array{?int, ?Visibility}> */
    private function rows(Profile $profile): array
    {
        return MemberProfile::query()->where('profile_id', $profile->getKey())->orderBy('id')->get()
            ->map(fn (MemberProfile $row): array => [$row->profile_option_id, $row->visibility])->all();
    }
}
