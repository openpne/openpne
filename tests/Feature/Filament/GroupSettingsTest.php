<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\GroupTalk\GroupTalkNotifyDefault;
use App\Features\GroupTalk\GroupTalkNotifyMode;
use App\Filament\Pages\GroupSettings;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A fresh install with no row is mentions-only, so the path asserted here is an administrator asking
 * for every message.
 */
class GroupSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_defaults_to_mentions_when_no_row_exists(): void
    {
        Livewire::test(GroupSettings::class)
            ->assertSet('data.group_talk_notify_default', GroupTalkNotifyMode::Mentions->value);
    }

    public function test_asking_for_every_message_takes_effect(): void
    {
        Livewire::test(GroupSettings::class)
            ->fillForm(['group_talk_notify_default' => GroupTalkNotifyMode::All->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'group_talk_notify_default', 'value' => 'all']);
        // The save clears the settings cache, so a service resolved afterwards reads the new mode.
        $this->assertSame(GroupTalkNotifyMode::All, app(GroupTalkNotifyDefault::class)->mode());
    }

    public function test_saved_value_round_trips_into_the_form(): void
    {
        $this->setSnsSetting(SnsSettingKey::GroupTalkNotifyDefault, GroupTalkNotifyMode::All->value);

        Livewire::test(GroupSettings::class)
            ->assertSet('data.group_talk_notify_default', GroupTalkNotifyMode::All->value);
    }

    public function test_switching_back_to_mentions_takes_effect(): void
    {
        $this->setSnsSetting(SnsSettingKey::GroupTalkNotifyDefault, GroupTalkNotifyMode::All->value);

        Livewire::test(GroupSettings::class)
            ->fillForm(['group_talk_notify_default' => GroupTalkNotifyMode::Mentions->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(GroupTalkNotifyMode::Mentions, app(GroupTalkNotifyDefault::class)->mode());
    }

    public function test_board_reply_links_are_off_until_switched_on(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        Livewire::test(GroupSettings::class)
            ->assertSet('data.group_topic_comment_reply', false)
            ->assertSet('data.group_event_comment_reply', false)
            ->fillForm(['group_topic_comment_reply' => true, 'group_event_comment_reply' => true])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'group_topic_comment_reply', 'value' => '1']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'group_event_comment_reply', 'value' => '1']);
        $this->assertTrue(app(SnsSettingService::class)->get(SnsSettingKey::GroupTopicCommentReply));
    }

    public function test_saved_reply_switches_round_trip_into_the_form(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $this->setSnsSetting(SnsSettingKey::GroupTopicCommentReply, true);
        $this->setSnsSetting(SnsSettingKey::GroupEventCommentReply, false);

        Livewire::test(GroupSettings::class)
            ->assertSet('data.group_topic_comment_reply', true)
            ->assertSet('data.group_event_comment_reply', false);
    }

    public function test_board_switches_exist_only_where_classic_is_served(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        Livewire::test(GroupSettings::class)
            ->assertFormFieldExists('group_topic_comment_reply')
            ->assertFormFieldExists('group_event_comment_reply');

        config(['openpne.surface_mode' => 'modern_only']);
        Livewire::test(GroupSettings::class)
            ->assertFormFieldHidden('group_topic_comment_reply')
            ->assertFormFieldHidden('group_event_comment_reply');
    }

    public function test_the_talk_section_is_served_on_every_surface_mode(): void
    {
        foreach (['classic_only', 'modern_only', 'classic_default'] as $mode) {
            config(['openpne.surface_mode' => $mode]);
            Livewire::test(GroupSettings::class)
                ->assertFormFieldExists('group_talk_notify_default')
                ->assertFormFieldVisible('group_talk_notify_default');
        }

        config(['openpne.surface_mode' => 'classic_only']);
        Livewire::test(GroupSettings::class)
            ->assertFormFieldExists('group_topic_comment_reply')
            ->assertDontSee('クラシックのみ');
    }

    public function test_saving_on_a_classic_only_install_writes_the_talk_default(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $this->setSnsSetting(SnsSettingKey::GroupTalkNotifyDefault, GroupTalkNotifyMode::All->value);

        Livewire::test(GroupSettings::class)
            ->fillForm(['group_talk_notify_default' => GroupTalkNotifyMode::Mentions->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'group_talk_notify_default', 'value' => GroupTalkNotifyMode::Mentions->value]);
    }

    public function test_saving_on_a_modern_only_install_leaves_a_stored_board_switch_alone(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $this->setSnsSetting(SnsSettingKey::GroupTopicCommentReply, true);

        Livewire::test(GroupSettings::class)
            ->fillForm(['group_talk_notify_default' => GroupTalkNotifyMode::All->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'group_topic_comment_reply', 'value' => '1']);
    }

    public function test_a_tab_opened_on_modern_only_leaves_the_board_switches_alone_after_classic_comes_back(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ModernOnly);
        $this->setSnsSetting(SnsSettingKey::GroupTopicCommentReply, true);
        $this->setSnsSetting(SnsSettingKey::GroupEventCommentReply, true);
        $page = Livewire::test(GroupSettings::class);

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicDefault);
        $page->fillForm(['group_talk_notify_default' => GroupTalkNotifyMode::All->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'group_talk_notify_default', 'value' => 'all']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'group_topic_comment_reply', 'value' => '1']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'group_event_comment_reply', 'value' => '1']);
    }

    public function test_a_tab_opened_with_classic_served_leaves_the_board_switches_alone_after_modern_only(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicDefault);
        $this->setSnsSetting(SnsSettingKey::GroupTopicCommentReply, true);
        $page = Livewire::test(GroupSettings::class)
            ->fillForm(['group_event_comment_reply' => true]);

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ModernOnly);
        $page->call('save')->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'group_topic_comment_reply', 'value' => '1']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'group_event_comment_reply']);
    }
}
