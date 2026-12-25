<?php

namespace Tests\Feature\Upgrade\Profile;

use App\Models\MemberProfile;
use App\Support\Visibility;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\ProfileAnswerPreflight;
use App\Upgrade\Steps\MemberProfileUpgrade;
use App\Upgrade\Steps\ProfileOptionUpgrade;
use App\Upgrade\Steps\ProfileUpgrade;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsSourceMembers;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * The profile steps, profiles and options first so the member_profiles FKs resolve. Source rows
 * carry OpenPNE 3's public_flag and the target stores Visibility values.
 */
class MemberProfileUpgradeSqlTest extends UpgradeSqlTestCase
{
    use SeedsSourceMembers;

    private int $memberId;

    protected function sourceTables(): array
    {
        return ['member', 'profile', 'profile_option', 'profile_option_translation', 'member_profile'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->memberId = $this->activeMember()->getKey();
    }

    public function test_single_value_text_is_copied_with_its_flag(): void
    {
        $this->seedProfile(1, 'custom_text', 'input');
        $this->seedMemberProfile(100, 1, ['value' => 'hello', 'public_flag' => 1, 'tree_key' => 100, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', [
            'id' => 100, 'profile_id' => 1, 'value' => 'hello', 'profile_option_id' => null, 'visibility' => 1, // SNS → Members
        ]);
    }

    public function test_preset_select_keeps_value_key(): void
    {
        $this->seedProfile(2, 'op_preset_sex', 'select');
        // OpenPNE 3 stores the choice value (Man), not M.
        $this->seedMemberProfile(200, 2, ['value' => 'Man', 'public_flag' => 2, 'tree_key' => 200, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 200, 'value' => 'Man', 'visibility' => 2]); // friend → Friends
    }

    public function test_text_form_type_value_is_copied_and_folded_to_input(): void
    {
        // OpenPNE 3 presets (postal_code/telephone_number) use form_type 'text'.
        $this->seedProfile(12, 'op_preset_postal_code', 'text');
        $this->seedMemberProfile(1200, 12, ['value' => '123-4567', 'public_flag' => 1, 'tree_key' => 1200, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 1200, 'value' => '123-4567']);
        $this->assertSame('input', DB::table('profiles')->where('id', 12)->value('form_type'));
    }

    public function test_custom_select_keeps_option_id(): void
    {
        $this->seedProfile(3, 'custom_sel', 'select');
        $this->seedProfileOption(50, 3);
        $this->seedMemberProfile(300, 3, ['value' => '', 'profile_option_id' => 50, 'public_flag' => 1, 'tree_key' => 300, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 300, 'profile_option_id' => 50]);
    }

    public function test_checkbox_keeps_children_drops_root_and_inherits_root_flag(): void
    {
        $this->seedProfile(4, 'custom_cb', 'checkbox', ['is_edit_public_flag' => 1]);
        $this->seedProfileOption(60, 4);
        $this->seedProfileOption(61, 4);
        // Root: no option, empty value, flag set (OpenPNE 3 stores the flag on the root only).
        $this->seedMemberProfile(400, 4, ['value' => '', 'public_flag' => 2, 'tree_key' => 400, 'lft' => 1, 'level' => 0]);
        $this->seedMemberProfile(401, 4, ['value' => '', 'profile_option_id' => 60, 'public_flag' => null, 'tree_key' => 400, 'lft' => 2, 'level' => 1]);
        $this->seedMemberProfile(402, 4, ['value' => '', 'profile_option_id' => 61, 'public_flag' => null, 'tree_key' => 400, 'lft' => 3, 'level' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseMissing('member_profiles', ['id' => 400]); // a root with choices is dropped
        $this->assertDatabaseHas('member_profiles', ['id' => 401, 'profile_option_id' => 60, 'visibility' => 2]); // friend → Friends, inherited from root
        $this->assertDatabaseHas('member_profiles', ['id' => 402, 'profile_option_id' => 61, 'visibility' => 2]);
    }

    /** OpenPNE 3 kept the answers of a field whose input type an administrator changed, and went on showing them. */
    public function test_an_answer_given_before_the_input_type_changed_fits_the_present_one(): void
    {
        foreach (['input' => 1, 'textarea' => 2, 'radio' => 3, 'select' => 4, 'checkbox' => 5, 'preset' => 6] as $name => $id) {
            $this->seedProfile($id, $name === 'preset' ? 'op_preset_sex' : "f_{$name}", $name === 'preset' ? 'select' : $name);
            foreach (['ja_JP' => ['赤', '青'], 'en' => ['Red', 'Blue']] as $lang => $words) {
                foreach ($words as $n => $word) {
                    $lang === 'ja_JP' ? $this->seedProfileOption($id * 10 + $n, $id) : null;
                    DB::table('profile_option_translation')->insert(['id' => $id * 10 + $n, 'lang' => $lang, 'value' => $word]);
                }
            }
        }
        $root = fn (int $id, int $profile, array $more) => $this->seedMemberProfile($id, $profile, $more + ['value' => '', 'tree_key' => $id, 'lft' => 1, 'level' => 0, 'public_flag' => 1]);
        $child = fn (int $id, int $root, int $profile, array $more) => $this->seedMemberProfile($id, $profile, $more + ['value' => '', 'tree_key' => $root, 'lft' => $id, 'level' => 1]);
        // Now texts: a select, a checkbox.
        $root(100, 1, ['profile_option_id' => 11]);
        $root(200, 2, []);
        $child(201, 200, 2, ['profile_option_id' => 20]);
        $child(202, 200, 2, ['profile_option_id' => 21]);
        // Now choices: a text that is an option, a checkbox with two, a radio, and a preset, which is no such case.
        $root(300, 3, ['value' => 'Blue']);
        $root(400, 4, []);
        $child(401, 400, 4, ['profile_option_id' => 41]);
        $child(402, 400, 4, ['profile_option_id' => 40]);
        $root(500, 5, ['profile_option_id' => 50]);
        $root(600, 6, ['value' => '赤']);

        $other = $this->activeMember()->getKey();
        $root(700, 1, ['member_id' => $other]);
        $child(701, 700, 1, ['member_id' => $other, 'profile_option_id' => null, 'value' => '2005']);
        $child(702, 700, 1, ['member_id' => $other, 'profile_option_id' => null, 'value' => '2']);
        $child(703, 700, 1, ['member_id' => $other, 'profile_option_id' => null, 'value' => '1']);
        $root(800, 2, ['member_id' => $other, 'value' => 'typed since', 'profile_option_id' => 20]);
        $root(900, 4, ['member_id' => $other, 'value' => '緑']);
        $root(1000, 5, ['member_id' => $other, 'value' => '緑']);
        // One that only a loose collation takes for an option, and choices whose option is gone or another field's.
        $third = $this->activeMember()->getKey();
        $root(1100, 3, ['member_id' => $third, 'value' => 'blue']);
        $root(1200, 4, ['member_id' => $third]);
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        $child(1201, 1200, 4, ['member_id' => $third, 'profile_option_id' => 9999]);
        $child(1202, 1200, 4, ['member_id' => $third, 'profile_option_id' => 30]);
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        DB::statement('ALTER TABLE `profile_option_translation` MODIFY `value` TEXT CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci');

        $this->runUpgrade();

        $this->assertSame([
            100 => ['青', null], 200 => ['赤, 青', null], 300 => ['Blue', 31], 400 => ['', 41], 500 => [null, 50], 600 => ['赤', null],
            700 => ['2005-2-1', null], 800 => ['typed since', null], 900 => ['緑', null], 1100 => ['blue', null], 1200 => ['', null],
        ], DB::table('member_profiles')->orderBy('id')->get()->mapWithKeys(fn (object $row): array => [$row->id => [$row->value, $row->profile_option_id]])->all());

        $warnings = (new ProfileAnswerPreflight)->inspect('', null)->warnings;
        $this->assertCount(1, $warnings);
        $this->assertSame(ProfileAnswerPreflight::message(['f_checkbox' => 1, 'f_radio' => 1, 'f_select' => 3]), $warnings[0]->message);
    }

    public function test_custom_date_is_composed_from_children(): void
    {
        $this->seedProfile(5, 'custom_date', 'date');
        $this->seedMemberProfile(500, 5, ['value' => '', 'public_flag' => 1, 'tree_key' => 500, 'lft' => 1]);
        $this->seedMemberProfile(501, 5, ['value' => '2020', 'tree_key' => 500, 'lft' => 2]);
        $this->seedMemberProfile(502, 5, ['value' => '3', 'tree_key' => 500, 'lft' => 3]);
        $this->seedMemberProfile(503, 5, ['value' => '5', 'tree_key' => 500, 'lft' => 4]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 500, 'value' => '2020-03-05']);
        $this->assertDatabaseMissing('member_profiles', ['id' => 501]); // children dropped
        $this->assertSame(1, MemberProfile::where('profile_id', 5)->count());
    }

    public function test_custom_date_without_children_keeps_the_root_value(): void
    {
        // The shape OpenPNE 3.10 actually writes: the root holds the date and there are no
        // year/month/day rows, so composing regardless would discard it.
        $this->seedProfile(11, 'joined_on', 'date');
        $this->seedMemberProfile(1100, 11, ['value' => '2019-04-01', 'public_flag' => 1, 'tree_key' => 1100, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 1100, 'value' => '2019-04-01']);
    }

    public function test_custom_date_children_win_over_the_value_on_the_root(): void
    {
        // OpenPNE 3 writes the date onto the root as well as into the children, and reads the
        // children whenever there are any — so where the two disagree, the composed value is the
        // one it displayed.
        $this->seedProfile(12, 'custom_date3', 'date');
        $this->seedMemberProfile(1200, 12, ['value' => '1999-12-31', 'public_flag' => 1, 'tree_key' => 1200, 'lft' => 1]);
        $this->seedMemberProfile(1201, 12, ['value' => '2020', 'tree_key' => 1200, 'lft' => 2]);
        $this->seedMemberProfile(1202, 12, ['value' => '3', 'tree_key' => 1200, 'lft' => 3]);
        $this->seedMemberProfile(1203, 12, ['value' => '5', 'tree_key' => 1200, 'lft' => 4]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 1200, 'value' => '2020-03-05']);
    }

    public function test_custom_date_keeps_a_year_below_100_as_written(): void
    {
        // OpenPNE 3 accepts a year of 20 and renders it as 0020, which MySQL's MAKEDATE() would read
        // as two-digit and move to 2020.
        $this->seedProfile(14, 'custom_date5', 'date');
        $this->seedMemberProfile(1400, 14, ['value' => '', 'public_flag' => 1, 'tree_key' => 1400, 'lft' => 1]);
        $this->seedMemberProfile(1401, 14, ['value' => '20', 'tree_key' => 1400, 'lft' => 2]);
        $this->seedMemberProfile(1402, 14, ['value' => '1', 'tree_key' => 1400, 'lft' => 3]);
        $this->seedMemberProfile(1403, 14, ['value' => '1', 'tree_key' => 1400, 'lft' => 4]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 1400, 'value' => '0020-01-01']);
    }

    public function test_custom_date_children_overflow_the_way_openpne3_composes_them(): void
    {
        // DateTime::setDate() rolls an impossible date forward, so a stored 2020-02-31 is one
        // OpenPNE 3 rendered as 2020-03-02.
        $this->seedProfile(13, 'custom_date4', 'date');
        $this->seedMemberProfile(1300, 13, ['value' => '', 'public_flag' => 1, 'tree_key' => 1300, 'lft' => 1]);
        $this->seedMemberProfile(1301, 13, ['value' => '2020', 'tree_key' => 1300, 'lft' => 2]);
        $this->seedMemberProfile(1302, 13, ['value' => '2', 'tree_key' => 1300, 'lft' => 3]);
        $this->seedMemberProfile(1303, 13, ['value' => '31', 'tree_key' => 1300, 'lft' => 4]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 1300, 'value' => '2020-03-02']);
    }

    public function test_custom_date_with_incomplete_children_is_null(): void
    {
        // Only year + month present (no day): OpenPNE 3 returns null, so we must not store a
        // malformed "2021-03".
        $this->seedProfile(9, 'custom_date2', 'date');
        $this->seedMemberProfile(900, 9, ['value' => '', 'tree_key' => 900, 'lft' => 1]);
        $this->seedMemberProfile(901, 9, ['value' => '2021', 'tree_key' => 900, 'lft' => 2]);
        $this->seedMemberProfile(902, 9, ['value' => '3', 'tree_key' => 900, 'lft' => 3]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 900, 'value' => null]);
    }

    public function test_undefined_datetime_sentinel_becomes_null(): void
    {
        $original = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        DB::statement("SET SESSION sql_mode = ''"); // allow the zero-date sentinel into the source row

        try {
            $this->seedProfile(10, 'op_preset_birthday', 'date');
            // The shape OpenID's import writes from a withheld date; an empty `value` would be NULLed anyway.
            $this->seedMemberProfile(1000, 10, ['value' => '0000-00-00', 'value_datetime' => '0000-00-00 00:00:00', 'public_flag' => 1, 'tree_key' => 1000, 'lft' => 1]);

            $this->runUpgrade();

            $this->assertNull(DB::table('member_profiles')->where('id', 1000)->value('value_datetime'));
        } finally {
            DB::statement("SET SESSION sql_mode = '{$original}'");
        }
    }

    public function test_year_one_sentinel_becomes_null(): void
    {
        $this->seedProfile(10, 'op_preset_birthday', 'date');
        // OpenPNE 3.1.4–3.3 wrote this beside an empty `value`; a truthy one leaves the YEAR arm alone to NULL it.
        $this->seedMemberProfile(1000, 10, ['value' => '1990-01-02', 'value_datetime' => '0001-01-01 00:00:00', 'public_flag' => 1, 'tree_key' => 1000, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 1000, 'value_datetime' => null]);
    }

    public function test_preset_date_is_single_value(): void
    {
        $this->seedProfile(6, 'op_preset_birthday', 'date');
        $this->seedMemberProfile(600, 6, ['value' => '1990-01-02', 'value_datetime' => '1990-01-02 00:00:00', 'public_flag' => 3, 'tree_key' => 600, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', [
            'id' => 600, 'value' => '1990-01-02', 'value_datetime' => '1990-01-02 00:00:00', 'visibility' => 3, // private → Private
        ]);
    }

    /** @return array<string, array{string, ?string}> */
    public static function birthdayValueCases(): array
    {
        return [
            'cleared by OpenPNE 3.8.14+' => ['', null],
            // Synthetic boundaries of getValue()'s PHP truthiness: '0' is falsy, ' ' truthy though PAD SPACE equals it to ''.
            'zero' => ['0', null],
            'space' => [' ', '1990-01-02 00:00:00'],
        ];
    }

    #[DataProvider('birthdayValueCases')]
    public function test_birthday_datetime_follows_whether_openpne3_showed_it(string $value, ?string $expected): void
    {
        $this->seedProfile(6, 'op_preset_birthday', 'date');
        $this->seedMemberProfile(600, 6, ['value' => $value, 'value_datetime' => '1990-01-02 00:00:00', 'public_flag' => 1, 'tree_key' => 600, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 600, 'value_datetime' => $expected]);
    }

    public function test_duplicate_roots_move_only_the_one_openpne3_showed(): void
    {
        // Two concurrent saves leave two roots; later saves rewrite only one, so the other keeps an old value and a wider flag.
        $this->seedProfile(15, 'custom_dup', 'input');
        $this->seedMemberProfile(1501, 15, ['value' => 'stale', 'public_flag' => 4, 'tree_key' => 1501, 'lft' => 1, 'level' => 0]);
        $this->seedMemberProfile(1500, 15, ['value' => 'shown', 'public_flag' => 3, 'tree_key' => 1500, 'lft' => 1, 'level' => 0]);

        $this->runUpgrade();

        $this->assertSame([1500], MemberProfile::where('profile_id', 15)->pluck('id')->all());
        $this->assertDatabaseHas('member_profiles', ['id' => 1500, 'value' => 'shown', 'visibility' => 3]);
    }

    /** @return array<string, array{?int, int}> */
    public static function legacyBesideRootCases(): array
    {
        return [
            // OpenPNE 3's profile page reads level 0 only, so a legacy row without it was never shown.
            'legacy row outside level 0' => [null, 1601],
            'legacy row at level 0 with the lower id' => [0, 1600],
        ];
    }

    #[DataProvider('legacyBesideRootCases')]
    public function test_legacy_row_beside_a_root_moves_only_when_openpne3_showed_it(?int $legacyLevel, int $moved): void
    {
        $this->seedProfile(16, 'op_preset_sex', 'select');
        $this->seedMemberProfile(1600, 16, ['value' => 'Man', 'public_flag' => 4, 'level' => $legacyLevel]);
        $this->seedMemberProfile(1601, 16, ['value' => 'Woman', 'public_flag' => 3, 'tree_key' => 1601, 'lft' => 1, 'level' => 0]);

        $this->runUpgrade();

        $this->assertSame([$moved], MemberProfile::where('profile_id', 16)->pluck('id')->all());
    }

    public function test_duplicate_custom_date_roots_move_only_the_lowest_id(): void
    {
        $this->seedProfile(17, 'custom_date6', 'date');
        foreach ([1700 => ['2020', '3', '5'], 1710 => ['1999', '1', '1']] as $root => $parts) {
            $this->seedMemberProfile($root, 17, ['value' => '', 'public_flag' => 1, 'tree_key' => $root, 'lft' => 1, 'level' => 0]);
            foreach ($parts as $i => $part) {
                $this->seedMemberProfile($root + $i + 1, 17, ['value' => $part, 'tree_key' => $root, 'lft' => $i + 2, 'level' => 1]);
            }
        }

        $this->runUpgrade();

        $this->assertSame([1700], MemberProfile::where('profile_id', 17)->pluck('id')->all());
        $this->assertDatabaseHas('member_profiles', ['id' => 1700, 'value' => '2020-03-05']);
    }

    public function test_a_custom_date_legacy_row_no_arm_moves_does_not_displace_the_root(): void
    {
        $this->seedProfile(22, 'custom_date7', 'date');
        $this->seedMemberProfile(2200, 22, ['value' => '1999-01-01', 'level' => 0]);
        $this->seedMemberProfile(2201, 22, ['value' => '2020-03-05', 'tree_key' => 2201, 'lft' => 1, 'level' => 0]);

        $this->runUpgrade();

        $this->assertSame([2201], MemberProfile::where('profile_id', 22)->pluck('id')->all());
    }

    public function test_a_single_value_child_no_arm_moves_does_not_displace_the_root(): void
    {
        $this->seedProfile(23, 'custom_d', 'input');
        $this->seedMemberProfile(2300, 23, ['value' => 'child', 'tree_key' => 2301, 'lft' => 2, 'level' => 0]);
        $this->seedMemberProfile(2301, 23, ['value' => 'root', 'tree_key' => 2301, 'lft' => 1, 'level' => 0]);

        $this->runUpgrade();

        $this->assertSame([2301], MemberProfile::where('profile_id', 23)->pluck('id')->all());
    }

    public function test_duplicate_birthday_roots_move_only_the_lowest_id(): void
    {
        $this->seedProfile(18, 'op_preset_birthday', 'date');
        $this->seedMemberProfile(1800, 18, ['value' => '1990-01-02', 'value_datetime' => '1990-01-02 00:00:00', 'public_flag' => 3, 'tree_key' => 1800, 'lft' => 1, 'level' => 0]);
        $this->seedMemberProfile(1801, 18, ['value' => '1985-05-05', 'value_datetime' => '1985-05-05 00:00:00', 'public_flag' => 4, 'tree_key' => 1801, 'lft' => 1, 'level' => 0]);

        $this->runUpgrade();

        $this->assertSame([1800], MemberProfile::where('profile_id', 18)->pluck('id')->all());
    }

    public function test_level_zero_rows_of_another_member_or_field_do_not_suppress_a_row(): void
    {
        $other = $this->activeMember()->getKey();
        $this->seedProfile(19, 'custom_a', 'input');
        $this->seedProfile(20, 'custom_b', 'input');
        $this->seedMemberProfile(1900, 19, ['member_id' => $other, 'value' => 'theirs', 'tree_key' => 1900, 'lft' => 1, 'level' => 0]);
        $this->seedMemberProfile(1901, 20, ['value' => 'other field', 'tree_key' => 1901, 'lft' => 1, 'level' => 0]);
        $this->seedMemberProfile(1902, 19, ['value' => 'mine', 'tree_key' => 1902, 'lft' => 1, 'level' => 0]);

        $this->runUpgrade();

        $this->assertSame([1900, 1902], MemberProfile::where('profile_id', 19)->orderBy('id')->pluck('id')->all());
    }

    public function test_rows_without_level_zero_keep_moving_as_before(): void
    {
        // Neither row is one OpenPNE 3's profile page read, so there is no shown row to prefer.
        $this->seedProfile(21, 'custom_c', 'input');
        $this->seedMemberProfile(2100, 21, ['value' => 'legacy']);
        $this->seedMemberProfile(2101, 21, ['value' => 'root', 'tree_key' => 2101, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertSame([2100, 2101], MemberProfile::where('profile_id', 21)->orderBy('id')->pluck('id')->all());
    }

    public function test_duplicate_checkbox_roots_move_only_the_children_of_the_one_openpne3_showed(): void
    {
        // Later saves rebuild only the lower-id root's children, so the other root keeps older children and the wider flag.
        $this->seedCheckboxRoots(24, [2400 => 3, 2401 => 4], level: 0);
        $this->seedMemberProfile(2402, 24, ['profile_option_id' => 240, 'tree_key' => 2401, 'lft' => 2, 'level' => 1]);
        $this->seedMemberProfile(2403, 24, ['profile_option_id' => 242, 'tree_key' => 2401, 'lft' => 3, 'level' => 1]);
        $this->seedMemberProfile(2410, 24, ['profile_option_id' => 240, 'tree_key' => 2400, 'lft' => 2, 'level' => 1]);
        $this->seedMemberProfile(2411, 24, ['profile_option_id' => 241, 'tree_key' => 2400, 'lft' => 3, 'level' => 1]);

        $this->runUpgrade();

        $this->assertSame([2410, 2411], MemberProfile::where('profile_id', 24)->orderBy('id')->pluck('id')->all());
        $this->assertSame([Visibility::Private], MemberProfile::where('profile_id', 24)->pluck('visibility')->unique()->values()->all());
    }

    public function test_a_childless_shown_checkbox_root_moves_its_visibility_and_no_older_choice(): void
    {
        // The member cleared every choice after the duplicate saves; OpenPNE 3 showed the field empty.
        $this->seedCheckboxRoots(25, [2500 => 3, 2501 => 4], level: 0);
        $this->seedMemberProfile(2502, 25, ['profile_option_id' => 250, 'tree_key' => 2501, 'lft' => 2, 'level' => 1]);

        $this->runUpgrade();

        $this->assertSame([[2500, null, Visibility::Private]], $this->movedRows(25));
    }

    public function test_a_childless_checkbox_root_moves_as_a_row_with_only_its_visibility(): void
    {
        $this->seedCheckboxRoots(32, [], level: 0);
        // Values left from before OpenPNE 3 changed the field's type to checkbox.
        $this->seedMemberProfile(3200, 32, ['value' => 'old text', 'value_datetime' => '2000-01-02 03:04:05', 'public_flag' => 2, 'tree_key' => 3200, 'lft' => 1, 'level' => 0]);

        $this->runUpgrade();

        $this->assertSame([[3200, null, Visibility::Friends]], $this->movedRows(32));
        $row = MemberProfile::find(3200);
        $this->assertNull($row->value);
        $this->assertNull($row->value_datetime);
    }

    public function test_a_childless_checkbox_root_of_a_field_members_cannot_set_the_visibility_of_stays_behind(): void
    {
        $this->seedCheckboxRoots(36, [3600 => 4], level: 0, editable: false);

        $this->runUpgrade();

        $this->assertSame([], $this->movedRows(36));
    }

    public function test_a_childless_checkbox_root_openpne3_did_not_show_stays_behind(): void
    {
        $this->seedCheckboxRoots(35, [3500 => 3, 3501 => 4], level: 0);
        $this->seedMemberProfile(3502, 35, ['profile_option_id' => 350, 'tree_key' => 3500, 'lft' => 2, 'level' => 1]);

        $this->runUpgrade();

        $this->assertSame([[3502, 350, Visibility::Private]], $this->movedRows(35));
    }

    public function test_a_child_without_a_choice_does_not_keep_its_root_behind(): void
    {
        $this->seedCheckboxRoots(37, [3700 => 3], level: 0);
        $this->seedMemberProfile(3701, 37, ['tree_key' => 3700, 'lft' => 2, 'level' => 1]);

        $this->runUpgrade();

        $this->assertSame([[3700, null, Visibility::Private]], $this->movedRows(37));
    }

    public function test_a_legacy_row_no_arm_moves_does_not_displace_a_childless_checkbox_root(): void
    {
        $this->seedCheckboxRoots(38, [], level: 0);
        $this->seedMemberProfile(3800, 38, ['level' => 0]);
        $this->seedMemberProfile(3801, 38, ['public_flag' => 3, 'tree_key' => 3801, 'lft' => 1, 'level' => 0]);

        $this->runUpgrade();

        $this->assertSame([[3801, null, Visibility::Private]], $this->movedRows(38));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function childlessCheckboxRootsLeftBehind(): array
    {
        return [
            // OpenPNE 3's editor read only level-0 rows (MemberProfileTable::getProfileListByMemberId()).
            'outside level 0' => [['level' => null]],
        ];
    }

    /** @param array<string, mixed> $root */
    #[DataProvider('childlessCheckboxRootsLeftBehind')]
    public function test_a_childless_checkbox_root_moves_only_in_the_shape_openpne3_edited(array $root): void
    {
        $this->seedCheckboxRoots(33, [], level: 0);
        $this->seedMemberProfile(3300, 33, $root + ['public_flag' => 3, 'tree_key' => 3300, 'lft' => 1, 'level' => 0]);

        $this->runUpgrade();

        $this->assertSame([], $this->movedRows(33));
    }

    public function test_an_empty_single_value_root_moves_with_its_visibility(): void
    {
        $this->seedProfile(34, 'custom_text34', 'input');
        $this->seedMemberProfile(3400, 34, ['value' => '', 'public_flag' => 3, 'tree_key' => 3400, 'lft' => 1, 'level' => 0]);

        $this->runUpgrade();

        $this->assertSame([[3400, null, Visibility::Private]], $this->movedRows(34));
    }

    public function test_checkbox_roots_without_level_zero_keep_moving_as_before(): void
    {
        $this->seedCheckboxRoots(26, [2600 => 3, 2601 => 4], level: null);
        $this->seedMemberProfile(2602, 26, ['profile_option_id' => 260, 'tree_key' => 2601, 'lft' => 2]);
        $this->seedMemberProfile(2603, 26, ['profile_option_id' => 261, 'tree_key' => 2600, 'lft' => 2]);

        $this->runUpgrade();

        $this->assertSame([2602, 2603], MemberProfile::where('profile_id', 26)->orderBy('id')->pluck('id')->all());
    }

    public function test_checkbox_roots_of_another_member_or_field_do_not_suppress_children(): void
    {
        $other = $this->activeMember()->getKey();
        $this->seedCheckboxRoots(28, [2700 => 3], level: 0);
        $this->seedCheckboxRoots(27, [], level: 0);
        $this->seedMemberProfile(2701, 27, ['member_id' => $other, 'public_flag' => 3, 'tree_key' => 2701, 'lft' => 1, 'level' => 0]);
        $this->seedMemberProfile(2702, 27, ['public_flag' => 4, 'tree_key' => 2702, 'lft' => 1, 'level' => 0]);
        $this->seedMemberProfile(2703, 27, ['profile_option_id' => 270, 'tree_key' => 2702, 'lft' => 2, 'level' => 1]);

        $this->runUpgrade();

        // 2701 is the other member's own childless root, moved for its visibility.
        $this->assertSame([2701, 2703], MemberProfile::where('profile_id', 27)->orderBy('id')->pluck('id')->all());
    }

    public function test_a_checkbox_root_outside_level_zero_yields_to_a_level_zero_root(): void
    {
        $this->seedCheckboxRoots(29, [2900 => 4], level: null);
        $this->seedMemberProfile(2901, 29, ['public_flag' => 3, 'tree_key' => 2901, 'lft' => 1, 'level' => 0]);
        $this->seedMemberProfile(2902, 29, ['profile_option_id' => 290, 'tree_key' => 2900, 'lft' => 2]);
        $this->seedMemberProfile(2903, 29, ['profile_option_id' => 291, 'tree_key' => 2901, 'lft' => 2, 'level' => 1]);

        $this->runUpgrade();

        $this->assertSame([2903], MemberProfile::where('profile_id', 29)->pluck('id')->all());
    }

    public function test_a_checkbox_legacy_row_no_arm_moves_does_not_displace_the_root(): void
    {
        $this->seedCheckboxRoots(30, [], level: 0);
        $this->seedMemberProfile(3000, 30, ['level' => 0]);
        $this->seedMemberProfile(3001, 30, ['public_flag' => 3, 'tree_key' => 3001, 'lft' => 1, 'level' => 0]);
        $this->seedMemberProfile(3002, 30, ['profile_option_id' => 300, 'tree_key' => 3001, 'lft' => 2, 'level' => 1]);

        $this->runUpgrade();

        $this->assertSame([3002], MemberProfile::where('profile_id', 30)->pluck('id')->all());
    }

    /** @return array<string, array{?int, list<int>}> */
    public static function orphanCheckboxChildCases(): array
    {
        return [
            'beside a level-0 root' => [0, [3102]],
            'without a level-0 root' => [null, [3101, 3102]],
        ];
    }

    #[DataProvider('orphanCheckboxChildCases')]
    public function test_a_checkbox_child_whose_root_is_gone_moves_only_without_a_level_zero_root(?int $rootLevel, array $moved): void
    {
        $this->seedCheckboxRoots(31, [3100 => 3], level: $rootLevel);
        $this->seedMemberProfile(3101, 31, ['profile_option_id' => 310, 'tree_key' => 3099, 'lft' => 2, 'level' => 1]);
        $this->seedMemberProfile(3102, 31, ['profile_option_id' => 311, 'tree_key' => 3100, 'lft' => 2, 'level' => 1]);

        $this->runUpgrade();

        $this->assertSame($moved, MemberProfile::where('profile_id', 31)->orderBy('id')->pluck('id')->all());
    }

    public function test_web_public_flag_maps_to_open(): void
    {
        $this->seedProfile(11, 'custom_web', 'input');
        $this->seedMemberProfile(1100, 11, ['value' => 'x', 'public_flag' => 4, 'tree_key' => 1100, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 1100, 'visibility' => 0]); // web → Open
    }

    public function test_invalid_public_flag_zero_becomes_null(): void
    {
        $this->seedProfile(7, 'custom_text2', 'input');
        $this->seedMemberProfile(700, 7, ['value' => 'x', 'public_flag' => 0, 'tree_key' => 700, 'lft' => 1]);

        $this->runUpgrade();

        $this->assertDatabaseHas('member_profiles', ['id' => 700, 'visibility' => null]);
    }

    public function test_profile_default_public_flag_maps_to_default_visibility(): void
    {
        // OpenPNE 3's preset form seeds default_public_flag = 0 (invalid) → Members(1); web=4 → Open(0).
        DB::table('profile')->insert([
            ['id' => 8, 'name' => 'op_preset_sex', 'form_type' => 'select', 'value_type' => 'string', 'default_public_flag' => 0, 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00'],
            ['id' => 81, 'name' => 'custom_web2', 'form_type' => 'input', 'value_type' => 'string', 'default_public_flag' => 4, 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00'],
        ]);

        DB::statement((new InsertSelectCompiler)->compile(new ProfileUpgrade));

        $this->assertSame(1, (int) DB::table('profiles')->where('id', 8)->value('default_visibility'));
        $this->assertSame(0, (int) DB::table('profiles')->where('id', 81)->value('default_visibility'));
    }

    /** @return list<array{int, ?int, ?Visibility}> */
    private function movedRows(int $profileId): array
    {
        return MemberProfile::where('profile_id', $profileId)->orderBy('id')->get()
            ->map(fn (MemberProfile $row): array => [$row->id, $row->profile_option_id, $row->visibility])->all();
    }

    private function runUpgrade(): void
    {
        $compiler = new InsertSelectCompiler;
        DB::statement($compiler->compile(new ProfileUpgrade));
        DB::statement($compiler->compile(new ProfileOptionUpgrade));
        DB::statement($compiler->compile(new MemberProfileUpgrade));
    }

    /** @param array<string, mixed> $overrides */
    private function seedProfile(int $id, string $name, string $formType, array $overrides = []): void
    {
        DB::table('profile')->insert($overrides + [
            'id' => $id,
            'name' => $name,
            'form_type' => $formType,
            'value_type' => 'string',
            'default_public_flag' => 1,
            'created_at' => '2018-01-01 00:00:00',
            'updated_at' => '2018-01-01 00:00:00',
        ]);
    }

    private function seedProfileOption(int $id, int $profileId): void
    {
        DB::table('profile_option')->insert([
            'id' => $id,
            'profile_id' => $profileId,
            'sort_order' => 0,
            'created_at' => '2018-01-01 00:00:00',
            'updated_at' => '2018-01-01 00:00:00',
        ]);
    }

    /**
     * Option ids are the profile id followed by 0, 1 or 2.
     *
     * @param  array<int, int>  $roots  root id => public_flag
     */
    private function seedCheckboxRoots(int $profileId, array $roots, ?int $level, bool $editable = true): void
    {
        $this->seedProfile($profileId, "custom_cb{$profileId}", 'checkbox', ['is_edit_public_flag' => (int) $editable]);
        foreach (range(0, 2) as $i) {
            $this->seedProfileOption($profileId * 10 + $i, $profileId);
        }
        foreach ($roots as $id => $flag) {
            $this->seedMemberProfile($id, $profileId, ['public_flag' => $flag, 'tree_key' => $id, 'lft' => 1, 'level' => $level]);
        }
    }

    private function seedMemberProfile(int $id, int $profileId, array $overrides): void
    {
        DB::table('member_profile')->insert(array_merge([
            'id' => $id,
            'member_id' => $this->memberId,
            'profile_id' => $profileId,
            'profile_option_id' => null,
            'value' => '',
            'value_datetime' => null,
            'public_flag' => null,
            'tree_key' => null,
            'lft' => null,
            'rgt' => null,
            'level' => null,
            'created_at' => '2019-01-01 00:00:00',
            'updated_at' => '2019-01-01 00:00:00',
        ], $overrides));
    }
}
