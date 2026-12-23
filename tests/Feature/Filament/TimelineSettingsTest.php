<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\Timeline\TimelineAutoPost;
use App\Features\Timeline\TimelinePosting;
use App\Filament\Pages\TimelineSettings;
use App\Models\Member;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\SnsSettingKey;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TimelineSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_enabling_web_public_posts_takes_effect(): void
    {
        Livewire::test(TimelineSettings::class)
            ->fillForm(['timeline_allow_web_public' => true])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'timeline_allow_web_public', 'value' => '1']);
    }

    public function test_saved_value_round_trips_into_the_form(): void
    {
        $this->setSnsSetting(SnsSettingKey::TimelineAllowWebPublic, true);

        Livewire::test(TimelineSettings::class)
            ->assertSet('data.timeline_allow_web_public', true);
    }

    public function test_closing_posting_takes_effect_and_round_trips(): void
    {
        Livewire::test(TimelineSettings::class)
            ->assertSet('data.timeline_posting_enabled', true)
            ->fillForm(['timeline_posting_enabled' => false])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'timeline_posting_enabled', 'value' => '0']);
        $this->assertFalse(TimelinePosting::enabled());

        Livewire::test(TimelineSettings::class)->assertSet('data.timeline_posting_enabled', false);
    }

    public function test_the_mail_default_is_on_until_turned_off_and_reaches_the_members_settings(): void
    {
        $member = Member::factory()->create();
        $this->assertTrue($member->wantsNotification(NotificationKind::TimelineNewPost, NotificationChannel::Mail));

        Livewire::test(TimelineSettings::class)
            ->assertSet('data.timeline_new_post_mail_default', true)
            ->fillForm(['timeline_new_post_mail_default' => false])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($member->wantsNotification(NotificationKind::TimelineNewPost, NotificationChannel::Mail));
        $this->assertFalse($member->wantsNotification(NotificationKind::TimelineNewPostOnlyFriends, NotificationChannel::Mail));
        $this->assertTrue($member->wantsNotification(NotificationKind::TimelineNewPost, NotificationChannel::Web));
        $this->assertTrue($member->wantsNotification(NotificationKind::DiaryNewPost, NotificationChannel::Mail));
    }

    public function test_a_page_opened_before_a_setting_existed_saves_without_touching_it(): void
    {
        $page = Livewire::test(TimelineSettings::class);
        $page->set('data', array_diff_key($page->get('data'), ['timeline_new_post_mail_default' => true]))
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'timeline_posting_enabled', 'value' => '1']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'timeline_new_post_mail_default']);
    }

    public function test_defaults_off_when_no_row_exists(): void
    {
        Livewire::test(TimelineSettings::class)
            ->assertSet('data.timeline_allow_web_public', false);
    }

    public function test_the_announcement_switches_are_off_until_turned_on_and_round_trip(): void
    {
        Livewire::test(TimelineSettings::class)
            ->assertSet('data.diary_auto_timeline_post', false)
            ->assertSet('data.group_auto_timeline_post', false)
            ->fillForm(['diary_auto_timeline_post' => true, 'group_auto_timeline_post' => true])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'diary_auto_timeline_post', 'value' => '1']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'group_auto_timeline_post', 'value' => '1']);
        $this->assertTrue(TimelineAutoPost::forDiaries());
        $this->assertTrue(TimelineAutoPost::forGroups());

        Livewire::test(TimelineSettings::class)
            ->assertSet('data.diary_auto_timeline_post', true)
            ->assertSet('data.group_auto_timeline_post', true);
    }
}
