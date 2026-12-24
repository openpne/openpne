<?php

namespace Tests\Feature\Profile;

use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Models\ProfileOption;
use App\Services\TermService;
use App\Support\PreferenceKey;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_reach_the_edit_page(): void
    {
        $this->get('/member/edit/profile')->assertRedirect('/login');
    }

    public function test_classic_edit_page_renders_fields_with_current_values(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['name' => 'fav_food', 'form_type' => 'input']);
        MemberProfile::factory()->create([
            'member_id' => $member->getKey(), 'profile_id' => $profile->getKey(), 'value' => 'ramen',
        ]);

        $this->actingAs($member)->get('/member/edit/profile')
            ->assertOk()
            ->assertSee('page_member_editProfile') // body id from the route parity
            ->assertSee('fav_food')
            ->assertSee('ramen');
    }

    public function test_the_classic_birthday_field_points_at_the_age_setting(): void
    {
        Profile::factory()->preset('birthday')->create(['form_type' => 'date']);

        $this->actingAs(Member::factory()->create())->get('/member/edit/profile')
            ->assertOk()
            ->assertSee('You can choose who can see your age on the "Settings" page.');
    }

    public function test_modern_edit_page_renders_the_form(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        Profile::factory()->create(['form_type' => 'input']);

        $this->actingAs($member)->get('/member/edit/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/edit-profile')
                ->where('form.name', $member->name)
                ->has('form.fields', 1)
            );
    }

    public function test_the_age_visibility_block_is_offered_with_a_birthday_item(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        Profile::factory()->preset('birthday')->create(['form_type' => 'date']);

        $this->actingAs($member)->get('/member/edit/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.age.value', Visibility::Private->value) // default Private (fail-closed)
                // Members/Friends/Private — Open is absent while web-public age is off.
                ->where('form.age.options', fn ($options) => collect($options)->pluck('value')->all() === [1, 2, 3]));
    }

    public function test_the_age_visibility_block_includes_web_public_when_enabled(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $this->setSnsSetting(SnsSettingKey::AllowWebPublicAge, true);
        $member = Member::factory()->create();
        Profile::factory()->preset('birthday')->create(['form_type' => 'date']);

        $this->actingAs($member)->get('/member/edit/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.age.options', fn ($options) => collect($options)->pluck('value')->all() === [0, 1, 2, 3]));
    }

    public function test_the_age_visibility_block_is_offered_when_the_birthday_is_hidden_from_the_form(): void
    {
        // is_disp_config off removes the birthday field from the edit form, but the item still
        // exists, so the age gate stays reachable (the client renders the block at the form's end).
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        Profile::factory()->preset('birthday')->create(['form_type' => 'date', 'is_disp_config' => false]);

        $this->actingAs($member)->get('/member/edit/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('form.fields', 0)
                ->where('form.age.value', Visibility::Private->value));
    }

    public function test_the_age_visibility_block_is_absent_without_a_birthday_item(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        Profile::factory()->create(['form_type' => 'input']); // some field, but no birthday → no age

        $this->actingAs($member)->get('/member/edit/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('form.age', null));
    }

    public function test_saving_the_profile_persists_the_submitted_age_visibility(): void
    {
        $member = Member::factory()->create();
        // Non-editable: the age gate is the subject; an editable field would demand its own select.
        Profile::factory()->preset('birthday')->create(['form_type' => 'date', 'is_edit_public_flag' => false]);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'age_visibility' => Visibility::Friends->value,
        ])->assertRedirect('/member/edit/profile');

        $this->assertDatabaseHas('member_preferences', [
            'member_id' => $member->getKey(), 'key' => 'age_visibility', 'value' => '2',
        ]);
    }

    public function test_an_unchanged_age_visibility_still_persists_an_explicit_row(): void
    {
        $member = Member::factory()->create();
        Profile::factory()->preset('birthday')->create(['form_type' => 'date', 'is_edit_public_flag' => false]);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'age_visibility' => Visibility::Private->value, // the shown default
        ])->assertRedirect('/member/edit/profile');

        $this->assertDatabaseHas('member_preferences', [
            'member_id' => $member->getKey(), 'key' => 'age_visibility', 'value' => '3',
        ]);
    }

    public function test_age_visibility_open_is_rejected_while_web_public_age_is_off(): void
    {
        $member = Member::factory()->create();
        Profile::factory()->preset('birthday')->create(['form_type' => 'date']);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'age_visibility' => Visibility::Open->value,
        ])->assertSessionHasErrors('age_visibility');

        $this->assertDatabaseMissing('member_preferences', [
            'member_id' => $member->getKey(), 'key' => 'age_visibility',
        ]);
    }

    public function test_a_stored_web_public_age_round_trips_while_web_public_age_is_off(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        $member->setPreference(PreferenceKey::AgeVisibility, Visibility::Open);
        Profile::factory()->preset('birthday')->create(['form_type' => 'date', 'is_edit_public_flag' => false]);

        $form = $this->actingAs($member)->get('/member/edit/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.age.options.0', ['value' => 0, 'label' => 'Anyone on the web (currently hidden by a site setting)']))
            ->inertiaProps('form');
        $shown = $form['age']['value'];

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => 'Renamed',
            'age_visibility' => $shown,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('member_preferences', [
            'member_id' => $member->getKey(), 'key' => 'age_visibility', 'value' => '0',
        ]);
    }

    public function test_age_visibility_is_ignored_without_a_birthday_item(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'age_visibility' => Visibility::Friends->value,
        ])->assertRedirect('/member/edit/profile');

        $this->assertDatabaseMissing('member_preferences', [
            'member_id' => $member->getKey(), 'key' => 'age_visibility',
        ]);
    }

    public function test_saves_a_text_value_and_the_member_name(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input']);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => 'New Nickname',
            'profile' => [$profile->getKey() => 'a typed value'],
            'visibility' => [$profile->getKey() => (string) Visibility::Members->value],
        ])->assertRedirect('/member/edit/profile');

        $this->assertSame('New Nickname', $member->fresh()->name);
        $this->assertDatabaseHas('member_profiles', [
            'member_id' => $member->getKey(), 'profile_id' => $profile->getKey(), 'value' => 'a typed value',
        ]);
    }

    public function test_a_missing_name_is_reported_under_the_nickname_term(): void
    {
        foreach (['ja', 'en'] as $locale) {
            DB::table('term_overrides')->insert(['name' => 'nickname', 'locale' => $locale, 'value' => 'Handle']);
        }
        app(TermService::class)->clearCache();

        $this->actingAs(Member::factory()->create())->post('/member/edit/profile', ['name' => ''])
            ->assertSessionHasErrors(['name' => __('validation.required', ['attribute' => 'Handle'])]);
    }

    public function test_preset_select_stores_the_choice_key_in_value(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->preset('sex')->create(['form_type' => 'select']);

        $this->save($member, [$profile->getKey() => 'Female']);

        $this->assertDatabaseHas('member_profiles', [
            'profile_id' => $profile->getKey(), 'value' => 'Female', 'profile_option_id' => null,
        ]);
    }

    public function test_custom_select_stores_the_option_id(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $option = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);

        $this->save($member, [$profile->getKey() => (string) $option->getKey()]);

        $this->assertDatabaseHas('member_profiles', [
            'profile_id' => $profile->getKey(), 'profile_option_id' => $option->getKey(), 'value' => null,
        ]);
    }

    public function test_checkbox_stores_one_row_per_chosen_option(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'checkbox']);
        $a = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $b = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);

        $this->save($member, [$profile->getKey() => [(string) $a->getKey(), (string) $b->getKey()]]);

        $rows = MemberProfile::query()->where('profile_id', $profile->getKey())->get();
        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing(
            [$a->getKey(), $b->getKey()],
            $rows->pluck('profile_option_id')->all(),
        );
    }

    public function test_preset_date_stores_value_datetime_custom_date_stores_value(): void
    {
        $member = Member::factory()->create();
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date']);
        $anniversary = Profile::factory()->create(['name' => 'anniversary', 'form_type' => 'date']);

        $this->save($member, [
            $birthday->getKey() => '1990-05-03',
            $anniversary->getKey() => '2000-01-02',
        ]);

        $birthdayRow = MemberProfile::query()->where('profile_id', $birthday->getKey())->first();
        $this->assertSame('1990-05-03', $birthdayRow->value_datetime?->format('Y-m-d'));
        $this->assertNull($birthdayRow->value);

        $anniversaryRow = MemberProfile::query()->where('profile_id', $anniversary->getKey())->first();
        $this->assertSame('2000-01-02', $anniversaryRow->value);
        $this->assertNull($anniversaryRow->value_datetime);
    }

    public function test_a_year_of_five_digits_is_refused(): void
    {
        $member = Member::factory()->create();
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date', 'is_edit_public_flag' => false]);
        $post = fn (string $date) => $this->actingAs($member)
            ->post('/member/edit/profile', ['name' => $member->name, 'profile' => [$birthday->getKey() => $date]]);

        // What a date field sends for a digit too many, and what PHP reads as the year 12025 and 10000.
        foreach (['12025-05-03', '+12025-01-01', '@253402300800', '+10000-01-01T00:00+14:00'] as $date) {
            $post($date)->assertSessionHasErrors("profile.{$birthday->getKey()}");
        }
        $this->assertSame(0, MemberProfile::query()->count());

        $post('9999-12-31')->assertSessionHasNoErrors();
        $this->assertSame(1, MemberProfile::query()->count());
    }

    public function test_country_value_is_saved_and_renders_localised(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->preset('country')->create(['form_type' => 'country_select']);

        $this->save($member, [$profile->getKey() => 'JP']);

        $row = MemberProfile::query()->where('profile_id', $profile->getKey())->first();
        $this->assertSame('JP', $row->value);
        $this->assertSame('日本', $row->displayValue('ja_JP'));
    }

    public function test_visibility_is_stored_for_an_editable_field(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_edit_public_flag' => true]);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => 'x'],
            'visibility' => [$profile->getKey() => Visibility::Friends->value],
        ])->assertRedirect('/member/edit/profile');

        $this->assertDatabaseHas('member_profiles', [
            'profile_id' => $profile->getKey(), 'visibility' => Visibility::Friends->value,
        ]);
    }

    public function test_visibility_is_ignored_for_a_non_editable_field(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_edit_public_flag' => false]);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => 'x'],
            'visibility' => [$profile->getKey() => Visibility::Open->value],
        ]);

        $row = MemberProfile::query()->where('profile_id', $profile->getKey())->first();
        $this->assertNull($row->visibility); // falls back to the field default in the read layer
    }

    public function test_empty_value_replaces_the_existing_row_with_one_holding_only_the_visibility(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input']);
        MemberProfile::factory()->create([
            'member_id' => $member->getKey(), 'profile_id' => $profile->getKey(), 'value' => 'old', 'visibility' => Visibility::Private,
        ]);

        $this->save($member, [$profile->getKey() => '']);

        $row = MemberProfile::query()->where('profile_id', $profile->getKey())->sole();
        $this->assertNull($row->value);
        $this->assertSame(Visibility::Members, $row->visibility);
    }

    public function test_required_field_rejects_an_empty_value(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_required' => true]);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => ''],
        ])->assertSessionHasErrors("profile.{$profile->getKey()}");
    }

    public function test_a_profile_field_error_is_reported_under_its_caption(): void
    {
        $member = Member::factory()->create(['locale' => 'ja']);
        $text = Profile::factory()->create(['form_type' => 'input', 'is_required' => true]);
        $text->setTranslation(Profile::translationLang(), 'Hometown');
        $checkbox = Profile::factory()->create(['form_type' => 'checkbox']);
        $checkbox->setTranslation(Profile::translationLang(), 'Hobbies');

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$text->getKey() => '', $checkbox->getKey() => ['999999']],
        ])->assertSessionHasErrors([
            "profile.{$text->getKey()}" => __('validation.required', ['attribute' => 'Hometown']),
            "profile.{$checkbox->getKey()}.0" => __('validation.in', ['attribute' => 'Hobbies']),
        ]);
    }

    public function test_value_regexp_rejects_a_non_matching_value(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input', 'value_regexp' => '/^\d{3}-\d{4}$/']);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => 'not-a-postcode'],
            'visibility' => [$profile->getKey() => (string) Visibility::Members->value],
        ])->assertSessionHasErrors("profile.{$profile->getKey()}");

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => '123-4567'],
            'visibility' => [$profile->getKey() => (string) Visibility::Members->value],
        ])->assertSessionHasNoErrors();
    }

    public function test_select_rejects_an_unknown_option(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'select']);
        ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => '999999'],
        ])->assertSessionHasErrors("profile.{$profile->getKey()}");
    }

    public function test_open_visibility_is_rejected_for_a_non_web_public_field(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create([
            'form_type' => 'input', 'is_edit_public_flag' => true, 'is_public_web' => false,
        ]);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => 'x'],
            'visibility' => [$profile->getKey() => Visibility::Open->value],
        ])->assertSessionHasErrors("visibility.{$profile->getKey()}");
    }

    public function test_unique_field_rejects_a_value_held_by_another_member(): void
    {
        $member = Member::factory()->create();
        $other = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_unique' => true]);
        MemberProfile::factory()->create([
            'member_id' => $other->getKey(), 'profile_id' => $profile->getKey(), 'value' => 'taken',
        ]);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => 'taken'],
        ])->assertSessionHasErrors("profile.{$profile->getKey()}");
    }

    public function test_unique_field_lets_a_member_resave_their_own_value(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_unique' => true]);
        MemberProfile::factory()->create([
            'member_id' => $member->getKey(), 'profile_id' => $profile->getKey(), 'value' => 'mine',
        ]);

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => 'mine'],
            'visibility' => [$profile->getKey() => (string) Visibility::Members->value],
        ])->assertSessionHasNoErrors();
    }

    public function test_stale_open_visibility_on_a_non_web_field_is_normalised_to_members(): void
    {
        // is_public_web was turned off after the value was set web-public, leaving a stored Open
        // that the form can no longer offer; it must surface as Members, not an out-of-range value.
        $member = Member::factory()->create();
        $profile = Profile::factory()->create([
            'form_type' => 'input', 'is_edit_public_flag' => true, 'is_public_web' => false,
        ]);
        MemberProfile::factory()->create([
            'member_id' => $member->getKey(), 'profile_id' => $profile->getKey(),
            'value' => 'x', 'visibility' => Visibility::Open,
        ]);

        config(['openpne.surface_mode' => 'modern_default']);
        $this->actingAs($member)->get('/member/edit/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.fields.0.visibility', Visibility::Members->value)
            );
    }

    public function test_date_field_enforces_the_admin_configured_min_and_max(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create([
            'name' => 'event_date', 'form_type' => 'date', 'value_min' => '2000-01-01', 'value_max' => '2020-12-31',
        ]);

        foreach (['1999-12-31', '2021-01-01'] as $outOfRange) {
            $this->actingAs($member)->post('/member/edit/profile', [
                'name' => $member->name,
                'profile' => [$profile->getKey() => $outOfRange],
                'visibility' => [$profile->getKey() => (string) Visibility::Members->value],
            ])->assertSessionHasErrors("profile.{$profile->getKey()}");
        }

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => '2010-06-15'],
            'visibility' => [$profile->getKey() => (string) Visibility::Members->value],
        ])->assertSessionHasNoErrors();
    }

    /** @return array<string, array{string, string}> */
    public static function storedDates(): array
    {
        return [
            'zero date' => ['0000-00-00', ''],
            'zero month and day' => ['1980-00-00', ''],
            'overflowing day' => ['2020-02-31', ''],
            'calendar date' => ['1990-05-03', '1990-05-03'],
            'other format the date rule accepts' => ['1990/5/3', '1990-05-03'],
        ];
    }

    #[DataProvider('storedDates')]
    public function test_the_edit_form_offers_a_stored_birthday_only_when_the_save_accepts_it_back(string $stored, string $offered): void
    {
        // A value-only birthday is what the upgrade leaves when OpenPNE 3's datetime was a zero date.
        $member = Member::factory()->create();
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date']);

        $row = $this->resaveFromTheEditForm($member, $birthday, $stored, $offered);

        $this->assertSame($offered === '' ? null : $offered, $row?->value_datetime?->format('Y-m-d'));
    }

    #[DataProvider('storedDates')]
    public function test_the_edit_form_offers_a_stored_custom_date_only_when_the_save_accepts_it_back(string $stored, string $offered): void
    {
        $member = Member::factory()->create();
        $anniversary = Profile::factory()->create(['name' => 'anniversary', 'form_type' => 'date']);

        $row = $this->resaveFromTheEditForm($member, $anniversary, $stored, $offered);

        $this->assertSame($offered === '' ? null : $offered, $row?->value);
    }

    /** @return array<string, array{string}> */
    public static function yearlessDates(): array
    {
        return ['padded' => ['0000-05-03'], 'unpadded' => ['0-5-3']];
    }

    #[DataProvider('yearlessDates')]
    public function test_a_birthday_stored_without_its_year_outlives_a_save_that_leaves_the_field_empty(string $stored): void
    {
        $member = Member::factory()->create();
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date', 'is_edit_public_flag' => true, 'default_visibility' => Visibility::Friends]);

        $row = $this->resaveFromTheEditForm($member, $birthday, $stored, '');

        $this->assertSame($stored, $row?->value);
        $this->assertNull($row->value_datetime);
        $this->assertSame(Visibility::Members, $row->visibility);
        $this->assertSame('05月03日', $row->displayValue());

        // A full date replaces it, and that one clears as usual.
        foreach (['1990-05-03' => '1990-05-03', '' => null] as $submitted => $expected) {
            $this->actingAs($member)->post('/member/edit/profile', [
                'name' => $member->name,
                'profile' => [$birthday->getKey() => $submitted],
                'visibility' => [$birthday->getKey() => (string) Visibility::Members->value],
            ])->assertSessionHasNoErrors();

            $row = MemberProfile::query()->where('profile_id', $birthday->getKey())->sole();
            $this->assertNull($row->value);
            $this->assertSame($expected, $row->value_datetime?->format('Y-m-d'));
        }
    }

    private function resaveFromTheEditForm(Member $member, Profile $profile, string $stored, string $offered): ?MemberProfile
    {
        config(['openpne.surface_mode' => 'modern_default']);
        MemberProfile::factory()->create([
            'member_id' => $member->getKey(), 'profile_id' => $profile->getKey(),
            'value' => $stored, 'value_datetime' => null,
        ]);

        $this->actingAs($member)->get('/member/edit/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('form.fields.0.value', $offered));

        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => [$profile->getKey() => $offered],
            'visibility' => [$profile->getKey() => (string) Visibility::Members->value],
        ])->assertSessionHasNoErrors();

        return MemberProfile::query()->where('profile_id', $profile->getKey())->first();
    }

    /**
     * Post the payload the real form always produces: a value AND the visibility select for every
     * editable field (the select is required — an omitted key would read as the admin default).
     *
     * @param  array<int, string|list<string>>  $values
     */
    private function save(Member $member, array $values): void
    {
        $this->actingAs($member)->post('/member/edit/profile', [
            'name' => $member->name,
            'profile' => $values,
            'visibility' => array_map(fn (): string => (string) Visibility::Members->value, $values),
        ])->assertRedirect('/member/edit/profile');
    }
}
