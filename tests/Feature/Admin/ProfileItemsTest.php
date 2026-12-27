<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminOperation;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Models\ProfileOption;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileItemsTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOM = [
        'creation_mode' => 'custom',
        'name' => 'fav_color',
        'form_type' => 'input',
        'caption_ja' => '好きな色',
        'caption_en' => 'Favorite color',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
    }

    /** @return array<string, mixed> */
    private function props(string $url): array
    {
        $props = [];
        $this->get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    /** @return list<string> */
    private function operations(): array
    {
        return AdminOperation::query()->orderBy('id')->get()->map(fn (AdminOperation $operation): string => $operation->operation->value.' '.($operation->details['name'] ?? ''))->all();
    }

    private function option(Profile $profile, string $ja, int $order = 0, string $en = ''): ProfileOption
    {
        $option = ProfileOption::factory()->create(['profile_id' => $profile->getKey(), 'sort_order' => $order]);
        $option->setLabel('ja_JP', $ja);
        if ($en !== '') {
            $option->setLabel('en', $en);
        }

        return $option;
    }

    /** @return list<string> */
    private function labels(Profile $profile): array
    {
        return $profile->options()->with('translations')->get()->map(fn (ProfileOption $option): string => $option->getLabel('ja_JP').'/'.$option->getLabel('en'))->all();
    }

    public function test_adds_a_field_of_the_sites_own_last_in_order(): void
    {
        $last = Profile::factory()->create(['sort_order' => 700]);

        $this->post('/admin/profiles', [...self::CUSTOM, 'default_visibility' => Visibility::Friends->value, 'value_max' => '20'])->assertSessionHasNoErrors()->assertRedirect(url('/admin/profiles'));

        $profile = Profile::where('name', 'fav_color')->sole();
        $this->assertSame([Visibility::Friends, 'string', null, '20', 710], [$profile->default_visibility, $profile->value_type, $profile->value_min, $profile->value_max, $profile->sort_order]);
        $this->assertSame(['好きな色', 'Favorite color'], [$profile->getCaption('ja_JP'), $profile->getCaption('en')]);
        $this->assertSame([true, true, true, false, false, true], [$profile->is_disp_regist, $profile->is_disp_config, $profile->is_disp_search, $profile->is_required, $profile->is_public_web, $profile->is_edit_public_flag]);
        $this->assertSame(['item.created 好きな色'], $this->operations());
        $this->assertSame([$last->id, $profile->id], array_slice(array_column($this->props('/admin/profiles')['groups'][0]['items'], 'id'), -2));
    }

    public function test_without_an_english_name_the_japanese_one_stands_in_until_one_is_given(): void
    {
        $this->post('/admin/profiles', [...self::CUSTOM, 'caption_en' => ''])->assertSessionHasNoErrors();
        $names = static fn (): array => array_map(Profile::where('name', 'fav_color')->sole()->getCaption(...), ['ja_JP', 'en']);
        $this->assertSame(['好きな色', '好きな色'], $names());

        $url = '/admin/profiles/'.Profile::where('name', 'fav_color')->sole()->id;
        $this->assertSame('', $this->props("{$url}/edit")['values']['caption_en']);
        $this->post($url, ['caption_ja' => '色の好み'])->assertSessionHasNoErrors();
        $this->assertSame(['色の好み', '色の好み'], $names());
        // The old name moved over to the English side is kept as typed.
        $this->post($url, ['caption_ja' => '好きな色', 'caption_en' => '色の好み'])->assertSessionHasNoErrors();
        $this->assertSame(['好きな色', '色の好み'], $names());
        $this->post($url, ['caption_en' => 'Color'])->assertSessionHasNoErrors();
        $this->post($url, ['caption_ja' => '好きな色'])->assertSessionHasNoErrors();
        $this->assertSame(['好きな色', 'Color'], $names());
    }

    public function test_a_choice_field_is_added_with_its_options_in_order(): void
    {
        $this->post('/admin/profiles', [...self::CUSTOM, 'form_type' => 'select', 'options' => [
            ['id' => -2, 'caption_ja' => '赤', 'caption_en' => 'Red'],
            ['id' => -1, 'caption_ja' => '青', 'caption_en' => null],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(['赤/Red', '青/'], $this->labels(Profile::where('name', 'fav_color')->sole()));
        $this->assertSame(['item.created 好きな色'], $this->operations());
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function presets(): array
    {
        return [
            // Its choices come from the catalog, not profile_options.
            'choices' => ['sex', 'op_preset_sex', 'select', 'string'],
            'a region, under the name all of them share' => ['region_JP', 'op_preset_region', 'region_select', 'JP'],
        ];
    }

    #[DataProvider('presets')]
    public function test_a_preset_takes_its_structure_from_the_catalog(string $key, string $name, string $formType, string $valueType): void
    {
        Profile::query()->delete();
        $this->assertContains($key, array_column($this->props('/admin/profiles/create')['presets'], 'value'));

        $this->post('/admin/profiles', ['creation_mode' => 'preset', 'preset_key' => $key, 'caption_ja' => '項目', 'caption_en' => 'Item', 'name' => 'x', 'form_type' => 'checkbox', 'options' => [['id' => -1, 'caption_ja' => 'a']]])
            ->assertSessionHasNoErrors();

        $profile = Profile::sole();
        $this->assertSame([$name, $formType, $valueType, 0], [$profile->name, $profile->form_type, $profile->value_type, $profile->options()->count()]);
        // One at a time, for the name is unique.
        $this->assertNotContains($key, array_column($this->props('/admin/profiles/create')['presets'], 'value'));
        $this->post('/admin/profiles', ['creation_mode' => 'preset', 'preset_key' => $key, 'caption_ja' => '項目', 'caption_en' => 'Item'])->assertSessionHasErrors('preset_key');
    }

    public function test_the_structure_of_a_preset_is_shown_and_not_changed(): void
    {
        $preset = Profile::where('name', 'op_preset_sex')->first() ?? Profile::factory()->preset('sex')->create(['form_type' => 'select']);
        $props = $this->props("/admin/profiles/{$preset->id}/edit");
        $this->assertSame('op_preset_sex', $props['locked']['name']);
        $this->assertCount(2, $props['locked']['choices']);
        $this->assertArrayNotHasKey('options', $props['values']);

        $this->post("/admin/profiles/{$preset->id}", ['name' => 'x', 'form_type' => 'input', 'is_unique' => true, 'is_required' => true, 'options' => [['id' => -1, 'caption_ja' => 'a']]])->assertSessionHasNoErrors();

        $preset->refresh();
        $this->assertSame(['op_preset_sex', 'select', false, true, 0], [$preset->name, $preset->form_type, $preset->is_unique, $preset->is_required, $preset->options()->count()]);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refused(): array
    {
        return [
            'the preset prefix' => [['name' => 'op_preset_hack'], 'name'],
            'a name of digits' => [['name' => '123'], 'name'],
            'a name not in ASCII' => [['name' => '日本語'], 'name'],
            'a name that is there' => [['name' => 'taken'], 'name'],
            'an unknown type' => [['form_type' => 'file'], 'form_type'],
            'a country for a text field' => [['value_type' => 'JP'], 'value_type'],
            'a bound longer than its column' => [['value_min' => '1'.str_repeat('0', 40)], 'value_min'],
            'a negative bound' => [['value_min' => '-1'], 'value_min'],
            'bounds the wrong way round' => [['value_min' => '10', 'value_max' => '9'], 'value_max'],
            'dates the wrong way round' => [['form_type' => 'date', 'value_min' => '2026-02-01', 'value_max' => '2026-01-31'], 'value_max'],
            'a length for a date' => [['form_type' => 'date', 'value_min' => '3'], 'value_min'],
            'no caption' => [['caption_ja' => ''], 'caption_ja'],
            'an option without a label' => [['form_type' => 'radio', 'options' => [['id' => -1, 'caption_ja' => '', 'caption_en' => 'Red']]], 'options.0.caption_ja'],
            'an unknown visibility' => [['default_visibility' => 9], 'default_visibility'],
            'arrays' => [['name' => ['x'], 'form_type' => ['x'], 'value_min' => ['x'], 'options' => 'x'], 'name'],
        ];
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('refused')]
    public function test_refuses(array $change, string $field): void
    {
        Profile::factory()->create(['name' => 'taken']);

        $this->post('/admin/profiles', [...self::CUSTOM, ...$change])->assertSessionHasErrors($field);
        $this->assertDatabaseMissing('profiles', ['name' => 'fav_color']);
    }

    public function test_an_edit_changes_what_was_sent_alone(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'input', 'value_min' => '2']);
        $profile->setTranslation('ja_JP', '旧', '説明');
        $profile->setTranslation('en', 'Old');

        $this->post("/admin/profiles/{$profile->id}", ['caption_ja' => '新'])->assertSessionHasNoErrors()->assertRedirect(url('/admin/profiles'));

        $profile = $profile->fresh();
        $this->assertSame(['新', '説明', 'Old', '2'], [$profile->getCaption('ja_JP'), $profile->getInfo('ja_JP'), $profile->getCaption('en'), $profile->value_min]);
    }

    public function test_a_value_type_brought_from_openpne_3_does_not_stop_a_save(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'input', 'value_type' => 'email']);

        $this->post("/admin/profiles/{$profile->id}", ['is_required' => true])->assertSessionHasNoErrors();

        $this->assertSame(['email', true], [$profile->refresh()->value_type, $profile->is_required]);
    }

    public function test_options_are_changed_ordered_added_and_removed_each_on_record(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $red = $this->option($profile, '赤', 1, 'Red');
        $blue = $this->option($profile, '青', 2);
        $green = $this->option($profile, '緑', 3);
        // Added by another administrator since the form was opened, and an option of another field.
        $late = $this->option($profile, '黒', 4);
        $other = $this->option(Profile::factory()->create(['form_type' => 'select']), '他');
        AdminOperation::query()->delete();

        $this->post("/admin/profiles/{$profile->id}", [
            'options' => [
                ['id' => $green->id, 'caption_ja' => '緑', 'caption_en' => ''],
                ['id' => $red->id, 'caption_ja' => '赤', 'caption_en' => ''],
                ['id' => -1, 'caption_ja' => '白', 'caption_en' => 'White'],
                ['id' => $other->id, 'caption_ja' => '盗', 'caption_en' => ''],
            ],
            'removed_options' => [$blue->id, $other->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['緑/', '赤/', '白/White', '黒/'], $this->labels($profile));
        $this->assertModelMissing($blue);
        $this->assertModelExists($late);
        $this->assertSame('他', $other->fresh()->getLabel('ja_JP'));
        $this->assertSame(['item.deleted 青', 'item.updated 赤', 'item.created 白', 'items.reordered '], $this->operations());

        AdminOperation::query()->delete();
        $this->post("/admin/profiles/{$profile->id}", ['options' => $this->props("/admin/profiles/{$profile->id}/edit")['values']['options']])->assertSessionHasNoErrors();
        $this->assertSame([], $this->operations());
    }

    public function test_an_option_without_a_japanese_label_does_not_stop_a_save_of_something_else(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'radio']);
        $option = ProfileOption::factory()->create(['profile_id' => $profile->getKey()]);
        $option->setLabel('en', 'Red');

        $this->post("/admin/profiles/{$profile->id}", ['is_required' => true])->assertSessionHasNoErrors();

        $this->assertTrue($profile->refresh()->is_required);
        $this->assertSame(['/Red'], $this->labels($profile));
    }

    public function test_what_another_administrator_did_to_the_options_since_stays(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $red = $this->option($profile, '赤', 1);
        $blue = $this->option($profile, '青', 2);
        $were = $this->props("/admin/profiles/{$profile->id}/edit")['values']['options'];
        $red->setLabel('ja_JP', '朱');
        $red->update(['sort_order' => 3]);

        $sent = $were;
        $sent[1]['caption_ja'] = '紺';
        $this->post("/admin/profiles/{$profile->id}", ['options' => [...$sent, ['id' => -1, 'caption_ja' => '緑', 'caption_en' => '']], 'options_were' => $were])->assertSessionHasNoErrors();

        $this->assertSame(['紺/', '朱/', '緑/'], $this->labels($profile));
        $this->assertNotContains('items.reordered ', $this->operations());

        $this->post("/admin/profiles/{$profile->id}", ['options' => array_reverse($were), 'options_were' => $were])->assertSessionHasNoErrors();
        $this->assertSame([$blue->id, $red->id], $profile->options()->limit(2)->pluck('id')->all());
    }

    public function test_an_option_longer_than_allowed_is_only_asked_about_when_it_is_changed(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $this->option($profile, str_repeat('長', 300), 1);
        $this->option($profile, '青', 2);
        $were = $this->props("/admin/profiles/{$profile->id}/edit")['values']['options'];

        $sent = $were;
        $sent[1]['caption_ja'] = '紺';
        $this->post("/admin/profiles/{$profile->id}", ['options' => $sent, 'options_were' => $were])->assertSessionHasNoErrors();
        $this->assertStringContainsString('紺', $this->labels($profile)[1]);

        $sent[0]['caption_ja'] .= '長';
        $this->post("/admin/profiles/{$profile->id}", ['options' => $sent, 'options_were' => $were])->assertSessionHasErrors('options.0.caption_ja');
    }

    public function test_a_required_choice_field_needs_an_option(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'radio', 'is_required' => false]);
        $option = $this->option($profile, '赤', 1);
        $url = "/admin/profiles/{$profile->id}";

        $this->post($url, ['is_required' => true, 'options' => [], 'removed_options' => [$option->id]])->assertSessionHasErrors('options');
        $this->assertSame(1, $profile->options()->count());
        $this->post($url, ['options' => [], 'removed_options' => [$option->id]])->assertSessionHasNoErrors();
        $this->post($url, ['is_required' => true])->assertSessionHasErrors('options');
        $this->post($url, ['is_required' => true, 'form_type' => 'input'])->assertSessionHasNoErrors();
    }

    public function test_a_field_without_a_place_is_listed_first_as_members_see_it(): void
    {
        $unplaced = Profile::factory()->create(['sort_order' => null]);

        $this->assertSame($unplaced->id, $this->props('/admin/profiles')['groups'][0]['items'][0]['id']);
    }

    public function test_the_options_of_a_former_choice_field_wait_for_it_to_be_one_again(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $option = $this->option($profile, '残り');

        $this->post("/admin/profiles/{$profile->id}", ['form_type' => 'input', 'value_type' => 'string', 'removed_options' => [$option->id]])->assertSessionHasNoErrors();
        $this->assertModelExists($option);
        $this->assertSame('残り', $this->props("/admin/profiles/{$profile->id}/edit")['values']['options'][0]['caption_ja']);
    }

    public function test_deleting_an_option_keeps_the_visibility_of_a_member_whose_last_choice_it_was(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'select']);
        $option = $this->option($profile, '赤');
        MemberProfile::query()->create(['member_id' => Member::factory()->create()->getKey(), 'profile_id' => $profile->getKey(), 'profile_option_id' => $option->getKey(), 'visibility' => Visibility::Private]);

        $this->post("/admin/profiles/{$profile->id}", ['options' => [], 'removed_options' => [$option->id]])->assertSessionHasNoErrors();

        $this->assertModelMissing($option);
        $row = MemberProfile::query()->sole();
        $this->assertSame([null, Visibility::Private], [$row->profile_option_id, $row->visibility]);
    }

    public function test_deleting_a_field_leaves_no_member_row_on_it(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'select']);
        MemberProfile::query()->create(['member_id' => Member::factory()->create()->getKey(), 'profile_id' => $profile->getKey(), 'profile_option_id' => $this->option($profile, '赤')->getKey(), 'visibility' => Visibility::Private]);

        $this->delete("/admin/profiles/{$profile->id}")->assertRedirect();

        $this->assertModelMissing($profile);
        $this->assertSame(0, MemberProfile::query()->count());
    }
}
