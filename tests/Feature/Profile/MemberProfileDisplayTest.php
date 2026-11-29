<?php

namespace Tests\Feature\Profile;

use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Models\ProfileOption;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MemberProfileDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_text_value_renders_verbatim(): void
    {
        $value = $this->valueFor(['form_type' => 'input'], ['value' => 'Hello there']);

        $this->assertSame('Hello there', $value->displayValue('ja_JP'));
    }

    public function test_preset_select_renders_the_localised_choice_label(): void
    {
        // OpenPNE 3 stores the choice value (Man), not M.
        $value = $this->valueFor(['name' => 'op_preset_sex', 'form_type' => 'select'], ['value' => 'Man']);

        $this->assertSame('男性', $value->displayValue('ja_JP'));
        $this->assertSame('Man', $value->displayValue('en'));
    }

    public function test_custom_select_renders_the_option_label(): void
    {
        $profile = Profile::factory()->create(['name' => 'fav_color', 'form_type' => 'select']);
        $option = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $option->setLabel('ja_JP', '赤');
        $value = MemberProfile::factory()->create([
            'profile_id' => $profile->getKey(),
            'profile_option_id' => $option->getKey(),
            'value' => '',
        ]);

        $this->assertSame('赤', $value->displayValue('ja_JP'));
    }

    public function test_birthday_renders_month_and_day_only(): void
    {
        // The birth year is stripped; it is revealed only through the separately-gated age.
        $value = $this->valueFor(
            ['name' => 'op_preset_birthday', 'form_type' => 'date'],
            ['value' => '1990-01-02', 'value_datetime' => '1990-01-02 00:00:00'],
        );

        $this->assertSame('01月02日', $value->displayValue('ja_JP'));
        $this->assertSame('January 2', $value->displayValue('en'));
    }

    public function test_birthday_with_only_a_value_string_still_hides_the_year(): void
    {
        // Inconsistent data (value_datetime missing): the birthday must still not leak the year.
        $value = $this->valueFor(
            ['name' => 'op_preset_birthday', 'form_type' => 'date'],
            ['value' => '1990-01-02', 'value_datetime' => null],
        );

        $this->assertSame('01月02日', $value->displayValue('ja_JP'));
        $this->assertStringNotContainsString('1990', $value->displayValue('ja_JP'));
    }

    public function test_birthday_with_an_unparseable_value_is_blank(): void
    {
        $value = $this->valueFor(
            ['name' => 'op_preset_birthday', 'form_type' => 'date'],
            ['value' => 'not-a-date', 'value_datetime' => null],
        );

        $this->assertSame('', $value->displayValue('ja_JP'));
    }

    /** @return array<string, array{string}> */
    public static function nonCalendarDates(): array
    {
        return [
            'zero date' => ['0000-00-00'],
            'zero month and day' => ['1980-00-00'],
            'zero day' => ['0000-05-00'],
            'overflowing day' => ['2020-02-31'],
            'blank' => [' '],
            'zeros without padding' => ['0-0-0'],
        ];
    }

    #[DataProvider('nonCalendarDates')]
    public function test_a_birthday_that_is_not_a_calendar_date_is_blank(string $value): void
    {
        // PHP rolls these into another date (0000-00-00 is November 30), one the member never entered.
        $value = $this->valueFor(
            ['name' => 'op_preset_birthday', 'form_type' => 'date'],
            ['value' => $value, 'value_datetime' => null],
        );

        $this->assertSame('', $value->displayValue('ja_JP'));
    }

    /** @return array<string, array{string}> */
    public static function yearZeroBirthdays(): array
    {
        return ['padded' => ['0000-05-03'], 'unpadded, as OpenID AX joins the parts' => ['0000-5-3']];
    }

    #[DataProvider('yearZeroBirthdays')]
    public function test_a_birthday_with_year_0_still_renders_its_month_and_day(string $value): void
    {
        // OpenPNE 3 shows a year-0 birthday's month and day.
        $value = $this->valueFor(
            ['name' => 'op_preset_birthday', 'form_type' => 'date'],
            ['value' => $value, 'value_datetime' => null],
        );

        $this->assertSame('05月03日', $value->displayValue('ja_JP'));
    }

    public function test_a_custom_date_saved_in_another_format_the_date_rule_accepts_still_renders(): void
    {
        $value = $this->valueFor(['name' => 'anniversary', 'form_type' => 'date'], ['value' => '2010/3/4']);

        $this->assertSame('2010-03-04', $value->displayValue('ja_JP'));
    }

    #[DataProvider('nonCalendarDates')]
    public function test_a_custom_date_that_is_not_a_calendar_date_is_blank(string $value): void
    {
        $value = $this->valueFor(['name' => 'anniversary', 'form_type' => 'date'], ['value' => $value]);

        $this->assertSame('', $value->displayValue('ja_JP'));
    }

    public function test_custom_date_keeps_the_full_date(): void
    {
        // Only the preset birthday is year-stripped; a custom date field keeps Y-m-d.
        $value = $this->valueFor(
            ['name' => 'anniversary', 'form_type' => 'date'],
            ['value' => '2010-03-04'],
        );

        $this->assertSame('2010-03-04', $value->displayValue('ja_JP'));
    }

    public function test_country_value_renders_the_localised_country_name(): void
    {
        $value = $this->valueFor(['name' => 'op_preset_country', 'form_type' => 'country_select'], ['value' => 'JP']);

        $this->assertSame('日本', $value->displayValue('ja_JP'));
        $this->assertSame('Japan', $value->displayValue('en'));
    }

    public function test_region_value_renders_the_localised_region_name(): void
    {
        $value = $this->valueFor(
            ['name' => 'op_preset_region', 'form_type' => 'region_select', 'value_type' => 'JP'],
            ['value' => 'Tokyo'],
        );

        $this->assertSame('東京都', $value->displayValue('ja_JP'));
        $this->assertSame('Tokyo', $value->displayValue('en'));
    }

    /** @param array<string, mixed> $profileAttrs @param array<string, mixed> $valueAttrs */
    private function valueFor(array $profileAttrs, array $valueAttrs): MemberProfile
    {
        $profile = Profile::factory()->create($profileAttrs);

        return MemberProfile::factory()->create(array_merge([
            'member_id' => Member::factory(),
            'profile_id' => $profile->getKey(),
        ], $valueAttrs));
    }
}
