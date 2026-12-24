<?php

namespace Tests\Feature\Profile;

use App\Features\Member\Queries\SearchMembers;
use App\Features\Profile\Actions\DeleteProfileOption;
use App\Features\Profile\Queries\EditProfileFields;
use App\Features\Profile\Queries\ShowProfile;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Models\ProfileOption;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeleteProfileOptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
    }

    /** @return array<string, array{string}> */
    public static function optionTypes(): array
    {
        return [
            'select' => ['select'],
            'radio' => ['radio'],
            'checkbox' => ['checkbox'],
        ];
    }

    #[DataProvider('optionTypes')]
    public function test_a_members_last_choice_leaves_the_chosen_visibility_and_the_editor_reopens_at_it(string $formType): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => $formType]);
        $chosen = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);

        $choice = (string) $chosen->getKey();
        $this->save($member, $profile, $formType === 'checkbox' ? [$choice] : $choice, Visibility::Private);
        app(DeleteProfileOption::class)($chosen);

        $this->assertModelMissing($chosen);
        $this->assertSame([[null, null, null, Visibility::Private]], $this->rows($profile));
        $this->actingAs($member)->get('/member/edit/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.fields.0.visibility', Visibility::Private->value)
                ->where('form.fields.0.value', $formType === 'checkbox' ? [] : ''));
    }

    public function test_a_kept_row_drops_what_an_upgraded_row_held_besides_the_choice(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $chosen = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $this->row($member, $chosen, Visibility::Friends, ['value' => 'old text', 'value_datetime' => '2001-02-03 00:00:00']);

        app(DeleteProfileOption::class)($chosen);

        $this->assertSame([[null, null, null, Visibility::Friends]], $this->rows($profile));
    }

    public function test_a_checkbox_choice_deleted_beside_another_leaves_only_the_other(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'checkbox']);
        $deleted = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $kept = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);

        $this->save($member, $profile, [(string) $deleted->getKey(), (string) $kept->getKey()], Visibility::Private);
        app(DeleteProfileOption::class)($deleted);

        $this->assertSame([[$kept->getKey(), null, null, Visibility::Private]], $this->rows($profile));
    }

    public function test_a_choice_beside_a_row_without_one_of_the_same_audience_leaves_only_that_row(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'checkbox']);
        $chosen = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $this->row($member, $chosen, Visibility::Private);
        MemberProfile::query()->create(['member_id' => $member->getKey(), 'profile_id' => $profile->getKey(), 'visibility' => Visibility::Private]);

        app(DeleteProfileOption::class)($chosen);

        $this->assertSame([[null, null, null, Visibility::Private]], $this->rows($profile));
    }

    /** @return array<string, array{?Visibility, ?Visibility, bool}> */
    public static function severalRows(): array
    {
        return [
            'the first narrower' => [Visibility::Private, Visibility::Members, true],
            'the first wider' => [Visibility::Members, Visibility::Private, true],
            'the first by the field default' => [null, Visibility::Open, true],
            'the second by the field default' => [Visibility::Private, null, true],
            'the same' => [Visibility::Private, Visibility::Private, false],
        ];
    }

    /** Rows brought from OpenPNE 3, whose first speaks for the field. */
    #[DataProvider('severalRows')]
    public function test_the_first_of_several_rows_keeps_the_audience_after_its_choice_is_deleted(?Visibility $first, ?Visibility $second, bool $kept): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'select']);
        [$deleted, $other] = ProfileOption::factory()->count(2)->create(['profile_id' => $profile->getKey()]);
        $this->row($member, $deleted, $first);
        $this->row($member, $deleted, Visibility::Open);
        $this->row($member, $other, $second);

        app(DeleteProfileOption::class)($deleted);

        $left = [$other->getKey(), null, null, $second];
        $this->assertSame($kept ? [[null, null, null, $first], $left] : [$left], $this->rows($profile));

        $field = app(EditProfileFields::class)($member)->sole();
        $this->assertSame([(string) $other->getKey(), $first ?? $profile->default_visibility], [$field->value, $field->visibility]);
    }

    public function test_a_later_row_goes_with_its_choice(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'select']);
        [$other, $deleted] = ProfileOption::factory()->count(2)->create(['profile_id' => $profile->getKey()]);
        $this->row($member, $other, Visibility::Private);
        $this->row($member, $deleted, Visibility::Open);

        app(DeleteProfileOption::class)($deleted);

        $this->assertSame([[$other->getKey(), null, null, Visibility::Private]], $this->rows($profile));
    }

    /** @return array<string, array{bool, ?Visibility}> */
    public static function nothingToKeep(): array
    {
        return [
            'a field whose visibility members cannot choose' => [false, Visibility::Private],
            'a row without a visibility' => [true, null],
        ];
    }

    #[DataProvider('nothingToKeep')]
    public function test_no_row_is_kept_without_a_visibility_the_member_chose(bool $editable, ?Visibility $visibility): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'select', 'is_edit_public_flag' => $editable]);
        $chosen = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $this->row($member, $chosen, $visibility);

        app(DeleteProfileOption::class)($chosen);

        $this->assertSame([], $this->rows($profile));
    }

    public function test_rows_on_other_options_and_fields_are_untouched(): void
    {
        [$one, $two] = Member::factory()->count(2)->create();
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $deleted = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $other = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $elsewhere = ProfileOption::factory()->create(['profile_id' => Profile::factory()->create(['form_type' => 'select'])->getKey()]);
        $this->row($one, $deleted, Visibility::Private);
        $this->row($two, $other, Visibility::Friends);
        $this->row($one, $elsewhere, Visibility::Open);

        app(DeleteProfileOption::class)($deleted);

        $this->assertSame([[null, null, null, Visibility::Private], [$other->getKey(), null, null, Visibility::Friends]], $this->rows($profile));
        $this->assertSame([[$elsewhere->getKey(), null, null, Visibility::Open]], $this->rows($elsewhere->profile));
    }

    public function test_a_choice_stored_twice_leaves_the_first_row(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'checkbox']);
        $chosen = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $this->row($member, $chosen, Visibility::Private);
        $this->row($member, $chosen, Visibility::Open);

        app(DeleteProfileOption::class)($chosen);

        $this->assertSame([[null, null, null, Visibility::Private]], $this->rows($profile));
    }

    public function test_a_row_on_another_field_naming_the_option_is_not_kept(): void
    {
        $member = Member::factory()->create();
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $other = Profile::factory()->create(['form_type' => 'select']);
        $chosen = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        MemberProfile::query()->create(['member_id' => $member->getKey(), 'profile_id' => $other->getKey(), 'profile_option_id' => $chosen->getKey(), 'visibility' => Visibility::Private]);

        app(DeleteProfileOption::class)($chosen);

        $this->assertSame([], $this->rows($other));
    }

    public function test_every_member_is_reached_past_the_first_thousand(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $chosen = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $now = now();
        // Chunked under the 999 bound parameters of SQLite before 3.32.
        foreach (array_chunk(range(1, 1001), 100) as $chunk) {
            DB::table('members')->insert(array_map(fn (int $i): array => ['name' => "m{$i}", 'created_at' => $now, 'updated_at' => $now], $chunk));
        }
        foreach (DB::table('members')->orderBy('id')->pluck('id')->chunk(100) as $ids) {
            DB::table('member_profiles')->insert($ids->map(fn ($id): array => [
                'member_id' => $id, 'profile_id' => $profile->getKey(), 'profile_option_id' => $chosen->getKey(), 'visibility' => Visibility::Private->value,
            ])->values()->all());
        }

        app(DeleteProfileOption::class)($chosen);

        $this->assertSame(1001, MemberProfile::query()->where('profile_id', $profile->getKey())->whereNull('profile_option_id')->where('visibility', Visibility::Private->value)->count());
        $this->assertSame(1001, MemberProfile::query()->count());
    }

    public function test_a_kept_row_shows_nothing_and_matches_no_search(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $select = Profile::factory()->create(['form_type' => 'select', 'is_public_web' => true]);
        $checkbox = Profile::factory()->create(['form_type' => 'checkbox', 'is_public_web' => true]);
        $a = ProfileOption::factory()->create(['profile_id' => $select->getKey()]);
        $x = ProfileOption::factory()->create(['profile_id' => $checkbox->getKey()]);
        $this->row($owner, $a, Visibility::Open);
        $this->row($owner, $x, Visibility::Open);
        $searches = [[$select, (string) $a->getKey()], [$checkbox, [(string) $x->getKey()]]];
        $found = fn (Profile $field, string|array $filter): array => app(SearchMembers::class)($viewer, '', [$field->getKey() => $filter], [])->pluck('id')->all();
        foreach ($searches as [$field, $filter]) {
            $this->assertContains($owner->getKey(), $found($field, $filter));
        }

        app(DeleteProfileOption::class)($a);
        app(DeleteProfileOption::class)($x);

        $this->assertSame(2, MemberProfile::query()->where('member_id', $owner->getKey())->whereNull('profile_option_id')->count());
        $this->assertSame([], app(ShowProfile::class)(null, $owner, 'ja_JP')->all());
        $this->assertSame([], app(ShowProfile::class)($owner, $owner, 'ja_JP')->all());
        foreach ($searches as [$field, $filter]) {
            $this->assertNotContains($owner->getKey(), $found($field, $filter));
        }
    }

    public function test_an_option_already_gone_is_left_alone(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $chosen = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $stale = ProfileOption::query()->findOrFail($chosen->getKey());
        $chosen->delete();

        app(DeleteProfileOption::class)($stale);

        $this->assertModelMissing($chosen);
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

    /** @param array<string, mixed> $extra */
    private function row(Member $member, ProfileOption $option, ?Visibility $visibility, array $extra = []): void
    {
        MemberProfile::query()->create([
            'member_id' => $member->getKey(),
            'profile_id' => $option->profile_id,
            'profile_option_id' => $option->getKey(),
            'visibility' => $visibility,
        ] + $extra);
    }

    /** @return list<array{?int, ?string, ?string, ?Visibility}> */
    private function rows(Profile $profile): array
    {
        return MemberProfile::query()->where('profile_id', $profile->getKey())->orderBy('id')->get()
            ->map(fn (MemberProfile $row): array => [$row->profile_option_id, $row->value, $row->value_datetime?->toDateTimeString(), $row->visibility])->all();
    }
}
