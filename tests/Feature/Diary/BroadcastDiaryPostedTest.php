<?php

declare(strict_types=1);

namespace Tests\Feature\Diary;

use App\Jobs\BroadcastDiaryPosted;
use App\Models\Diary;
use App\Models\Member;
use App\Notifications\Diary\DiaryPostedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ReadsBroadcasts;
use Tests\Concerns\SqliteBindLimit;
use Tests\TestCase;

class BroadcastDiaryPostedTest extends TestCase
{
    use ReadsBroadcasts;
    use RefreshDatabase;
    use SqliteBindLimit;

    private function broadcast(Diary $diary): void
    {
        app()->call([new BroadcastDiaryPosted((int) $diary->getKey()), 'handle']);
    }

    private function makeFriends(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }

    public function test_a_members_diary_notifies_every_other_active_member(): void
    {
        Notification::fake();
        [$author, $reader, $other] = Member::factory()->count(3)->create()->all();
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->broadcast($diary);

        foreach ([$reader, $other] as $recipient) {
            $this->assertSame(['mail', 'database'], $this->channelsTold($recipient, DiaryPostedNotification::class));
        }
        // Never the author.
        $this->assertSame([], $this->channelsTold($author, DiaryPostedNotification::class));
    }

    public function test_a_site_that_mails_no_new_post_by_default_mails_only_those_who_chose_it(): void
    {
        Notification::fake();
        $this->setSnsSetting(SnsSettingKey::DiaryNewPostMailDefault, false);
        [$author, $quiet, $chose, $friendOnly, $stranger, $off] = Member::factory()->count(6)->create()->all();
        $this->makeFriends($author, $friendOnly);
        $chose->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Mail, true);
        $friendOnly->setNotificationSetting(NotificationKind::DiaryNewPostOnlyFriends, NotificationChannel::Mail, true);
        $stranger->setNotificationSetting(NotificationKind::DiaryNewPostOnlyFriends, NotificationChannel::Mail, true);
        $off->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Web, false);

        $this->broadcast(Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]));

        foreach ([[$quiet, ['database']], [$chose, ['mail', 'database']], [$friendOnly, ['mail', 'database']], [$stranger, ['database']]] as [$member, $expected]) {
            $this->assertSame($expected, $this->channelsTold($member, DiaryPostedNotification::class));
        }
        $this->assertSame([], $this->channelsTold($off, DiaryPostedNotification::class));
    }

    public function test_a_friends_diary_notifies_only_the_authors_friends(): void
    {
        Notification::fake();
        [$author, $friend, $stranger] = Member::factory()->count(3)->create()->all();
        $this->makeFriends($author, $friend);
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Friends]);

        $this->broadcast($diary);

        $this->assertNotSame([], $this->channelsTold($friend, DiaryPostedNotification::class));
        $this->assertSame([], $this->channelsTold($stranger, DiaryPostedNotification::class));
    }

    public function test_a_private_diary_notifies_nobody(): void
    {
        Notification::fake();
        [$author, $other] = Member::factory()->count(2)->create()->all();
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Private]);

        $this->broadcast($diary);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_banned_and_blocked_members_are_excluded(): void
    {
        Notification::fake();
        [$author, $banned, $blocked] = Member::factory()->count(3)->create()->all();
        $banned->forceFill(['is_login_rejected' => true])->save();
        DB::table('member_blocks')->insert(['blocker_id' => $blocked->getKey(), 'blocked_id' => $author->getKey(), 'created_at' => now()]);
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->broadcast($diary);

        $this->assertSame([], $this->channelsTold($banned, DiaryPostedNotification::class));
        $this->assertSame([], $this->channelsTold($blocked, DiaryPostedNotification::class));
    }

    public function test_opting_out_of_diary_new_post_drops_the_channel(): void
    {
        Notification::fake();
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $reader->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Mail, false);
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->broadcast($diary);

        // Not a friend, so the friends-only variant cannot re-add mail — database only remains.
        $this->assertSame(['database'], $this->channelsTold($reader, DiaryPostedNotification::class));
    }

    public function test_a_stored_choice_to_keep_a_kind_on_is_no_opt_out(): void
    {
        Notification::fake();
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $reader->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Mail, true);
        $reader->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Web, true);
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->broadcast($diary);

        $this->assertSame(['mail', 'database'], $this->channelsTold($reader, DiaryPostedNotification::class));
    }

    public function test_the_friends_only_variant_still_reaches_a_friend_who_turned_off_the_broad_kind(): void
    {
        Notification::fake();
        [$author, $friend] = Member::factory()->count(2)->create()->all();
        $this->makeFriends($author, $friend);
        // Broad kind off on both channels; only the friends-only variant keeps the friend subscribed.
        $friend->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Mail, false);
        $friend->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Web, false);
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->broadcast($diary);

        $this->assertSame(['mail', 'database'], $this->channelsTold($friend, DiaryPostedNotification::class));
    }

    public function test_with_friends_off_the_friends_only_variant_reaches_no_one_and_the_broad_kind_still_does(): void
    {
        Notification::fake();
        $this->setSnsSetting(Feature::Friend->settingKey(), false);
        [$author, $friend, $bystander] = Member::factory()->count(3)->create()->all();
        $this->makeFriends($author, $friend);
        $friend->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Mail, false);
        $friend->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Web, false);
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->broadcast($diary);

        $this->assertSame([], $this->channelsTold($friend, DiaryPostedNotification::class));
        // The broad kind is not a friend lens and keeps reaching everyone.
        $this->assertNotSame([], $this->channelsTold($bystander, DiaryPostedNotification::class));
    }

    public function test_both_kinds_off_drops_a_friend_entirely(): void
    {
        Notification::fake();
        [$author, $friend] = Member::factory()->count(2)->create()->all();
        $this->makeFriends($author, $friend);
        foreach ([NotificationKind::DiaryNewPost, NotificationKind::DiaryNewPostOnlyFriends] as $kind) {
            foreach ([NotificationChannel::Mail, NotificationChannel::Web] as $channel) {
                $friend->setNotificationSetting($kind, $channel, false);
            }
        }
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->broadcast($diary);

        $this->assertSame([], $this->channelsTold($friend, DiaryPostedNotification::class));
    }

    public function test_should_send_drops_a_diary_since_narrowed(): void
    {
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
        $notification = new DiaryPostedNotification($diary, $author, ['mail', 'database']);

        $this->assertTrue($notification->shouldSend($reader->fresh(), 'mail'));

        $diary->forceFill(['visibility' => Visibility::Private])->save();

        $this->assertFalse($notification->shouldSend($reader->fresh(), 'mail'));
    }

    public function test_should_send_drops_a_block_landing_while_queued(): void
    {
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $diary = Diary::factory()->create(['member_id' => $author->getKey()]);
        $notification = new DiaryPostedNotification($diary, $author, ['mail']);

        $this->assertTrue($notification->shouldSend($reader->fresh(), 'mail'));

        DB::table('member_blocks')->insert(['blocker_id' => $author->getKey(), 'blocked_id' => $reader->getKey(), 'created_at' => now()]);

        $this->assertFalse($notification->shouldSend($reader->fresh(), 'mail'));
    }

    public function test_should_send_drops_a_reader_who_blocked_the_author_while_queued(): void
    {
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $diary = Diary::factory()->create(['member_id' => $author->getKey()]);
        $notification = new DiaryPostedNotification($diary, $author, ['mail']);

        $this->assertTrue($notification->shouldSend($reader->fresh(), 'mail'));

        DB::table('member_blocks')->insert(['blocker_id' => $reader->getKey(), 'blocked_id' => $author->getKey(), 'created_at' => now()]);

        $this->assertFalse($notification->shouldSend($reader->fresh(), 'mail'));
    }

    public function test_should_send_drops_a_ban_landing_while_queued(): void
    {
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $diary = Diary::factory()->create(['member_id' => $author->getKey()]);
        $notification = new DiaryPostedNotification($diary, $author, ['mail']);

        $this->assertTrue($notification->shouldSend($reader->fresh(), 'database'));

        $reader->forceFill(['is_login_rejected' => true])->save();

        $this->assertFalse($notification->shouldSend($reader->fresh(), 'database'));
    }

    public function test_a_member_without_an_address_gets_the_feed_row_but_no_mail(): void
    {
        Notification::fake();
        $author = Member::factory()->create();
        $noAddress = Member::factory()->create(['email' => null]);
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $this->broadcast($diary);

        $this->assertSame(['database'], $this->channelsTold($noAddress, DiaryPostedNotification::class));
    }

    public function test_an_opt_out_holds_in_a_full_chunk(): void
    {
        Notification::fake();
        $ids = $this->manyMembers(1000);
        $last = Member::query()->findOrFail(end($ids));
        $last->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Mail, false);

        $diary = Diary::factory()->create(['member_id' => Member::factory()->create()->getKey(), 'visibility' => Visibility::Members]);

        $this->withinSqliteBindLimit(fn () => $this->broadcast($diary));

        Notification::assertSentTimes(DiaryPostedNotification::class, 999);
        $this->assertDatabaseCount('notifications', 1000);
        $this->assertSame(['database'], $this->channelsTold($last, DiaryPostedNotification::class));
    }
}
