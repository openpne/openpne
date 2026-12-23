<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\FeatureSettings;
use App\Models\Member;
use App\Support\Feature;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class FeatureSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_page_renders_a_toggle_for_every_unit(): void
    {
        $component = Livewire::test(FeatureSettings::class)->assertOk();

        foreach (Feature::cases() as $feature) {
            $component->assertFormFieldExists($feature->settingKey()->value);
        }
    }

    public function test_every_unit_shows_its_default_when_no_row_exists(): void
    {
        $component = Livewire::test(FeatureSettings::class);

        foreach (Feature::cases() as $feature) {
            $component->assertSet("data.{$feature->settingKey()->value}", $feature !== Feature::UploadFile);
        }
    }

    public function test_an_operator_can_switch_the_upload_box_on(): void
    {
        Livewire::test(FeatureSettings::class)
            ->assertSet('data.feature_upload_file_enabled', false)
            ->fillForm(['feature_upload_file_enabled' => true])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_upload_file_enabled', 'value' => '1']);
        $this->assertTrue(Feature::UploadFile->enabled());
    }

    public function test_an_operator_can_switch_group_talk_off_and_on(): void
    {
        Livewire::test(FeatureSettings::class)
            ->assertSet('data.feature_group_talk_enabled', true)
            ->fillForm(['feature_group_talk_enabled' => true])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_group_talk_enabled', 'value' => '1']);
        $this->assertTrue(Feature::GroupTalk->enabled());
    }

    public function test_under_classic_only_the_talk_toggle_is_offered_like_every_other_unit(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);

        Livewire::test(FeatureSettings::class)
            ->assertOk()
            ->assertSet('data.feature_group_talk_enabled', false)
            ->fillForm(['feature_group_talk_enabled' => true])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_group_talk_enabled', 'value' => '1']);
    }

    public function test_a_stored_value_round_trips_into_the_form(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureDirectMessageEnabled, false);

        Livewire::test(FeatureSettings::class)
            ->assertSet('data.feature_direct_message_enabled', false)
            ->assertSet('data.feature_diary_enabled', true);
    }

    public function test_saving_writes_a_row_for_every_key(): void
    {
        Livewire::test(FeatureSettings::class)
            ->fillForm(['feature_diary_enabled' => false])
            ->call('save')
            ->assertHasNoErrors();

        foreach (SnsSettingKey::inGroup(SettingGroup::Features) as $key) {
            $this->assertDatabaseHas('sns_settings', [
                'key' => $key->value,
                'value' => in_array($key, [SnsSettingKey::FeatureDiaryEnabled, SnsSettingKey::FeatureUploadFileEnabled], true) ? '0' : '1',
            ]);
        }
    }

    public function test_a_page_opened_before_a_unit_existed_saves_without_touching_it(): void
    {
        $page = Livewire::test(FeatureSettings::class);
        $page->instance()->data = array_diff_key($page->instance()->data, ['feature_block_enabled' => true]);
        $page->instance()->data['feature_mcp_enabled'] = false;
        $page->instance()->save();

        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_mcp_enabled', 'value' => '0']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'feature_block_enabled']);
        $this->assertTrue(Feature::Block->enabled());
    }

    public function test_every_unit_saved_off_stores_zero_and_reads_disabled(): void
    {
        // The encode / coerce arms have a default arm, so a key missing from them would save '' and read enabled.
        $off = [];
        foreach (Feature::cases() as $feature) {
            $off[$feature->settingKey()->value] = false;
        }

        Livewire::test(FeatureSettings::class)
            ->fillForm($off)
            ->call('save')
            ->assertHasNoErrors();

        foreach (Feature::cases() as $feature) {
            $this->assertDatabaseHas('sns_settings', ['key' => $feature->settingKey()->value, 'value' => '0']);
            $this->assertFalse($feature->enabled(), $feature->value);
        }
    }

    public function test_switching_a_unit_off_takes_effect_immediately(): void
    {
        // Read first, so the save has a populated settings cache to clear.
        $this->assertTrue(Feature::Diary->enabled());

        Livewire::test(FeatureSettings::class)
            ->fillForm(['feature_diary_enabled' => false])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse(Feature::Diary->enabled());
        $this->assertTrue(Feature::DirectMessage->enabled());
    }

    public function test_switching_communities_off_takes_their_topics_and_events_with_them(): void
    {
        Livewire::test(FeatureSettings::class)
            ->fillForm(['feature_group_enabled' => false])
            ->call('save')
            ->assertHasNoErrors();

        // The topic/event rows stay '1'; the dependency resolves in the registry, not in storage.
        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_group_topic_enabled', 'value' => '1']);
        $this->assertFalse(Feature::GroupTopic->enabled());
        $this->assertFalse(Feature::GroupEvent->enabled());
    }

    public function test_nested_toggles_read_as_disabled_while_their_container_is_off(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);

        Livewire::test(FeatureSettings::class)
            ->assertFormFieldIsDisabled('feature_group_topic_enabled')
            ->assertFormFieldIsDisabled('feature_group_event_enabled')
            ->assertFormFieldIsEnabled('feature_diary_enabled');
    }

    /** The container toggle is live: flipping it re-renders the nested state before any save. */
    public function test_flipping_the_container_disables_the_nested_toggles_without_a_save(): void
    {
        Livewire::test(FeatureSettings::class)
            ->assertFormFieldIsEnabled('feature_group_topic_enabled')
            ->fillForm(['feature_group_enabled' => false])
            ->assertFormFieldIsDisabled('feature_group_topic_enabled')
            ->assertFormFieldIsDisabled('feature_group_event_enabled')
            ->fillForm(['feature_group_enabled' => true])
            ->assertFormFieldIsEnabled('feature_group_topic_enabled');
    }

    /**
     * disabled() skips dehydration by default, and save-all falls back to the enabled default for a
     * missing key — dehydrated() is what keeps a disabled child's stored '0' from silently flipping
     * to '1' on save.
     */
    public function test_saving_with_the_container_off_preserves_a_disabled_childs_stored_value(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTopicEnabled, false);

        Livewire::test(FeatureSettings::class)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_group_topic_enabled', 'value' => '0']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_group_event_enabled', 'value' => '1']);
    }

    public function test_members_and_guests_cannot_reach_the_page(): void
    {
        $url = FeatureSettings::getUrl();

        $this->signOutAdmin();
        $this->get($url)->assertRedirect(route('login'));

        $this->actingAs(Member::factory()->create(), 'member')
            ->get($url)
            ->assertForbidden();
    }
}
