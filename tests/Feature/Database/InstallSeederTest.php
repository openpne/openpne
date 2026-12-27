<?php

namespace Tests\Feature\Database;

use App\Models\Banner;
use App\Models\Member;
use App\Models\Navigation;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use Database\Seeders\GadgetSeeder;
use Database\Seeders\InstallSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class InstallSeederTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = ['profiles', 'navigations', 'gadgets', 'banners'];

    public function test_an_empty_site_gets_every_default_set(): void
    {
        $this->seed(InstallSeeder::class);

        foreach (self::TABLES as $table) {
            $this->assertTrue(DB::table($table)->exists(), "{$table} is seeded");
        }
    }

    public function test_a_second_run_adds_nothing(): void
    {
        $this->seed(InstallSeeder::class);
        $counts = $this->counts();

        $this->seed(InstallSeeder::class);

        $this->assertSame($counts, $this->counts());
    }

    public function test_a_site_with_any_navigation_row_is_left_alone(): void
    {
        Navigation::create(['type' => 'default', 'uri' => '/custom', 'sort_order' => 0]);

        $this->seed(InstallSeeder::class);

        $this->assertSame(1, Navigation::count());
        foreach (['profiles', 'gadgets', 'banners'] as $table) {
            $this->assertFalse(DB::table($table)->exists(), "{$table} stays empty");
        }
    }

    public function test_banner_rows_alone_do_not_count_as_initialised(): void
    {
        // The admin Banner page creates these four on first open.
        foreach (['top_before', 'top_after', 'side_before', 'side_after'] as $name) {
            Banner::firstOrCreate(['name' => $name]);
        }

        $this->seed(InstallSeeder::class);

        foreach (['profiles', 'navigations', 'gadgets'] as $table) {
            $this->assertTrue(DB::table($table)->exists(), "{$table} is seeded");
        }
        $this->assertSame(4, Banner::count());
    }

    public function test_a_new_site_starts_with_blocking_off_and_every_other_unit_as_with_no_rows(): void
    {
        $before = Feature::enabledMap();

        $this->seed(InstallSeeder::class);

        $this->assertSame([...$before, 'block' => false], Feature::enabledMap());
    }

    public function test_a_new_site_mails_no_new_post_until_a_member_or_the_administrator_asks_for_it(): void
    {
        $this->seed(InstallSeeder::class);
        $member = Member::factory()->create();

        foreach (NotificationKind::wiredCases() as $kind) {
            $newPost = in_array($kind, [NotificationKind::TimelineNewPost, NotificationKind::TimelineNewPostOnlyFriends, NotificationKind::DiaryNewPost, NotificationKind::DiaryNewPostOnlyFriends], true);
            $this->assertSame(! $newPost && ! in_array($kind, [NotificationKind::GroupTalkNewMessage, NotificationKind::GroupTalkReply, NotificationKind::GroupEventParticipation], true), $member->wantsNotification($kind, NotificationChannel::Mail), $kind->value);
        }
        $this->assertTrue($member->wantsNotification(NotificationKind::TimelineNewPost, NotificationChannel::Web));
    }

    public function test_a_new_site_notifies_of_every_talk_message_on_the_site_but_not_by_mail(): void
    {
        $this->seed(InstallSeeder::class);
        $member = Member::factory()->create();

        $this->assertTrue($member->wantsNotification(NotificationKind::GroupTalkNewMessage, NotificationChannel::Web));
        $this->assertFalse($member->wantsNotification(NotificationKind::GroupTalkNewMessage, NotificationChannel::Mail));
    }

    public function test_a_second_run_keeps_blocking_as_the_administrator_set_it(): void
    {
        $this->seed(InstallSeeder::class);
        $this->setSnsSetting(SnsSettingKey::FeatureBlockEnabled, true);
        DB::table('navigations')->delete();
        DB::table('gadgets')->delete();
        DB::table('profiles')->delete();

        $this->seed(InstallSeeder::class);

        $this->assertTrue(Feature::Block->enabled());
    }

    public function test_a_site_that_already_has_members_keeps_blocking_on(): void
    {
        // Migrated without openpne:install and in use since, then installed over.
        Member::factory()->create();

        $this->seed(InstallSeeder::class);

        $this->assertTrue(DB::table('navigations')->exists());
        $this->assertTrue(Feature::Block->enabled());
        $this->assertTrue(Member::query()->sole()->wantsNotification(NotificationKind::TimelineNewPost, NotificationChannel::Mail));
        $this->assertFalse(Member::query()->sole()->wantsNotification(NotificationKind::GroupTalkNewMessage, NotificationChannel::Web));
    }

    public function test_a_failing_seeder_leaves_no_partial_state(): void
    {
        $this->app->bind(GadgetSeeder::class, fn () => new class extends Seeder
        {
            public function run(): void
            {
                throw new RuntimeException('gadget seeding failed');
            }
        });

        try {
            $this->seed(InstallSeeder::class);
            $this->fail('the failure propagates');
        } catch (RuntimeException) {
        }

        foreach (self::TABLES as $table) {
            $this->assertFalse(DB::table($table)->exists(), "{$table} is rolled back");
        }
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $counts = [];
        foreach (self::TABLES as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
