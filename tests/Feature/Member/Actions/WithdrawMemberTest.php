<?php

declare(strict_types=1);

namespace Tests\Feature\Member\Actions;

use App\Features\Group\Actions\AcceptAdminTransfer;
use App\Features\Group\Actions\JoinGroup;
use App\Features\Group\Actions\RequestAdminTransfer;
use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\GroupMembership;
use App\Features\Group\GroupRole;
use App\Features\Member\Actions\SetAvatar;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Member\Events\MemberWithdrawn;
use App\Files\MemberFilePurgeException;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DiaryImage;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\TimelinePostImage;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class WithdrawMemberTest extends TestCase
{
    use CapturesSecurityLog, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Reserve id 1 as the un-withdrawable primary member so factory subjects below get id >= 2.
        Member::factory()->create(['id' => 1]);
    }

    private function withdraw(Member $member): void
    {
        app(WithdrawMember::class)($member);
    }

    /** A member holding the two polymorphic stores no foreign key reaches: their feed and a device. */
    private function memberWithAFeedAndADevice(string $endpoint): Member
    {
        $member = Member::factory()->create();
        $member->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'test',
            'data' => ['kind' => 'test'],
        ]);
        $member->updatePushSubscription($endpoint, str_repeat('k', 87), str_repeat('a', 22), 'aes128gcm');

        return $member;
    }

    public function test_deletes_the_member_and_cascade_owned_rows(): void
    {
        $member = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $member->getKey()]);
        $membership = GroupMember::factory()->create(['member_id' => $member->getKey()]);

        $this->captureSecurityLog();
        $this->withdraw($member);

        $this->assertModelMissing($member);
        $this->assertModelMissing($diary);
        $this->assertModelMissing($membership);

        $context = $this->assertOneSecurityEvent('member.withdrawn');
        $this->assertSame('self', $context['actor']);
    }

    public function test_deletes_personal_access_tokens_the_cascade_cannot_reach(): void
    {
        // `tokenable` is polymorphic, so no foreign key sweeps these and a reused member id would
        // inherit them.
        $member = Member::factory()->create();
        $member->createToken('mcp', ['mcp:read']);
        $bystander = Member::factory()->create();
        $bystander->createToken('mcp', ['mcp:read']);

        $this->withdraw($member);

        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $member->getKey()]);
        $this->assertSame(1, $bystander->tokens()->count());
    }

    public function test_deletes_the_notification_feed_and_push_subscriptions_the_cascade_cannot_reach(): void
    {
        // Polymorphic for the same reason the tokens are, and carrying the same id-reuse hazard: a
        // surviving subscription would push the next holder of this id's notifications to a
        // stranger's browser.
        $member = $this->memberWithAFeedAndADevice('https://push.example.test/withdrawn');
        $bystander = $this->memberWithAFeedAndADevice('https://push.example.test/bystander');

        $this->withdraw($member);

        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $member->getKey(), 'notifiable_type' => 'member']);
        $this->assertSame(0, $member->pushSubscriptions()->count());
        $this->assertSame(1, $bystander->notifications()->count());
        $this->assertSame(1, $bystander->pushSubscriptions()->count());
    }

    public function test_purges_image_bytes_of_owned_diaries_and_timeline_posts(): void
    {
        $member = Member::factory()->create();

        $diary = Diary::factory()->create(['member_id' => $member->getKey()]);
        $diaryImage = DiaryImage::factory()->create(['diary_id' => $diary->getKey()]);
        $post = TimelinePost::factory()->create(['member_id' => $member->getKey()]);
        $postImage = TimelinePostImage::factory()->create(['timeline_post_id' => $post->getKey()]);

        $diaryFile = File::findOrFail($diaryImage->file_id);
        $postFile = File::findOrFail($postImage->file_id);

        $this->withdraw($member);

        $this->assertModelMissing($diaryFile);
        $this->assertModelMissing($postFile);
    }

    private function fileOwnedBy(string $type, int $id, string $name = ''): File
    {
        return File::factory()->create([
            'related_entity_type' => $type,
            'related_entity_id' => $id,
            'name' => $name !== '' ? $name : Str::random(40),
        ]);
    }

    public function test_deletes_every_file_the_member_owns_not_only_the_avatar(): void
    {
        $member = Member::factory()->create();
        $id = (int) $member->getKey();
        app(SetAvatar::class)($member, UploadedFile::fake()->image('me.png', 10, 10));
        $avatar = $member->fresh()->avatar->file;
        // The shapes an upgrade leaves: a second profile photo, and an upload-plugin file named after its owner.
        $photo = $this->fileOwnedBy('member', $id);
        $upload = $this->fileOwnedBy('member', $id, "/m{$id}/1700000000report.pdf");
        $bystanders = $this->fileOwnedBy('member', (int) Member::factory()->create()->getKey());
        // Owner ids are per type, so this file shares the member's number without being theirs.
        $sameNumber = $this->fileOwnedBy('diary', $id);

        $this->withdraw($member);

        $this->assertModelMissing($avatar);
        $this->assertSame(0, DB::table('file_bin')->where('file_id', $avatar->getKey())->count());
        $this->assertModelMissing($photo);
        $this->assertModelMissing($upload);
        $this->assertModelExists($bystanders);
        $this->assertModelExists($sameNumber);
    }

    public function test_deletes_the_files_of_the_members_ai_accounts(): void
    {
        $owner = Member::factory()->create();
        $account = Member::factory()->aiAccount($owner)->create();
        $file = $this->fileOwnedBy('member', (int) $account->getKey());

        $this->withdraw($owner);

        $this->assertModelMissing($account);
        $this->assertModelMissing($file);
    }

    public function test_deletes_past_the_first_page_of_files(): void
    {
        // More rows than one lazyById page, so an offset-paged read that deletes as it goes would skip some.
        $member = Member::factory()->create();
        $now = now();
        foreach (array_chunk(array_map(fn (int $i): array => [
            'name' => "bulk-{$i}",
            'type' => 'image/png',
            'byte_size' => 0,
            'related_entity_type' => 'member',
            'related_entity_id' => $member->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ], range(1, 250)), 100) as $part) {
            DB::table('files')->insert($part);
        }

        $this->withdraw($member);

        $this->assertSame(0, File::query()->where('related_entity_type', 'member')->where('related_entity_id', $member->getKey())->count());
    }

    public function test_a_file_that_fails_to_delete_is_reported_and_the_rest_of_the_withdrawal_completes(): void
    {
        Exceptions::fake();
        Event::fake([MemberWithdrawn::class]);
        $member = Member::factory()->create();
        $id = (int) $member->getKey();
        $failing = $this->fileOwnedBy('member', $id);
        $others = [$this->fileOwnedBy('member', $id), $this->fileOwnedBy('member', $id)];
        File::deleting(function (File $file) use ($failing): void {
            if ($file->is($failing)) {
                throw new RuntimeException('disk refused');
            }
        });

        $this->captureSecurityLog();
        $this->withdraw($member);

        $this->assertModelMissing($member);
        $this->assertModelExists($failing);
        foreach ($others as $file) {
            $this->assertModelMissing($file);
        }
        Exceptions::assertReported(fn (MemberFilePurgeException $e): bool => str_contains($e->getMessage(), "File [{$failing->getKey()}] of deleted member [{$id}]"));
        $this->assertOneSecurityEvent('member.withdrawn');
        Event::assertDispatched(MemberWithdrawn::class);
    }

    public function test_a_failing_query_for_the_files_is_reported_and_the_rest_of_the_withdrawal_completes(): void
    {
        Exceptions::fake();
        Event::fake([MemberWithdrawn::class]);
        $member = Member::factory()->create();
        $id = (int) $member->getKey();
        $file = $this->fileOwnedBy('member', $id);
        DB::listen(function (QueryExecuted $query): void {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'related_entity_type')) {
                throw new RuntimeException('connection lost');
            }
        });

        $this->captureSecurityLog();
        $this->withdraw($member);

        $this->assertModelMissing($member);
        $this->assertModelExists($file);
        Exceptions::assertReported(fn (MemberFilePurgeException $e): bool => str_contains($e->getMessage(), "Files of deleted member [{$id}]"));
        $this->assertOneSecurityEvent('member.withdrawn');
        Event::assertDispatched(MemberWithdrawn::class);
    }

    public function test_a_member_delete_the_database_refuses_keeps_every_member_file(): void
    {
        // Outside a transaction an after-commit callback runs at once, so a purge registered before the DELETE would already have run.
        $owner = Member::factory()->create();
        Member::factory()->aiAccount($owner)->create();
        $file = $this->fileOwnedBy('member', (int) $owner->getKey());

        try {
            $owner->delete();
            $this->fail('expected the AI account to hold the owner row');
        } catch (QueryException) {
            // expected
        }

        $this->assertModelExists($owner);
        $this->assertModelExists($file);
    }

    public function test_a_rolled_back_member_delete_keeps_every_member_file(): void
    {
        $member = Member::factory()->create();
        $file = $this->fileOwnedBy('member', (int) $member->getKey());
        // The bytes live in rows the rollback restores, so only a delete reaching the model shows an early purge.
        $purged = 0;
        File::deleting(function () use (&$purged): void {
            $purged++;
        });
        // Runs after MemberObserver::deleted has registered the deferred purge, which the rollback must discard.
        Member::deleted(function (): void {
            throw new RuntimeException('boom');
        });

        try {
            DB::transaction(fn () => $member->delete());
            $this->fail('expected the delete to throw');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertModelExists($member);
        $this->assertModelExists($file);
        $this->assertSame(0, $purged);
    }

    /** A reply goes with the member row's cascade, which reaches no reaction — the sweep is the action's. */
    public function test_sweeps_the_reactions_others_left_on_the_members_replies(): void
    {
        $member = Member::factory()->create();
        $root = TimelinePost::factory()->create();
        $reply = TimelinePost::factory()->replyTo($root)->create(['member_id' => $member->getKey()]);
        $bystander = Member::factory()->create();
        $reply->reactions()->create(['member_id' => $bystander->getKey(), 'emoji' => "\u{1F44D}"]);
        $root->reactions()->create(['member_id' => $bystander->getKey(), 'emoji' => "\u{1F44D}"]);

        $this->withdraw($member);

        $this->assertDatabaseMissing('timeline_posts', ['id' => $reply->getKey()]);
        $this->assertDatabaseMissing('reactions', ['reactable_id' => $reply->getKey()]);
        $this->assertDatabaseHas('reactions', ['reactable_id' => $root->getKey()]);
    }

    /** A post from another device between the drain and the member lock goes by the cascade, which reaches no reaction. */
    public function test_sweeps_the_reactions_on_a_thread_posted_after_the_drain(): void
    {
        $member = Member::factory()->create();
        $drained = TimelinePost::factory()->create(['member_id' => $member->getKey()]);
        $bystander = Member::factory()->create();
        $late = null;

        // Fires inside the drain's delete of $drained: after the enumeration, before the member lock.
        TimelinePost::deleted(function (TimelinePost $post) use (&$late, $drained, $member, $bystander): void {
            if ($late === null && $post->is($drained)) {
                $late = TimelinePost::factory()->create(['member_id' => $member->getKey()]);
                $reply = TimelinePost::factory()->replyTo($late)->create();
                $late->reactions()->create(['member_id' => $bystander->getKey(), 'emoji' => "\u{1F44D}"]);
                $reply->reactions()->create(['member_id' => $bystander->getKey(), 'emoji' => "\u{1F44D}"]);
            }
        });

        $this->withdraw($member);

        $this->assertNotNull($late);
        $this->assertDatabaseMissing('timeline_posts', ['id' => $late->getKey()]);
        $this->assertDatabaseCount('reactions', 0);
    }

    /** An entry from another device between the drain and the member lock goes by the cascade, which reaches no reaction. */
    public function test_sweeps_the_reactions_on_an_entry_posted_after_the_drain(): void
    {
        $member = Member::factory()->create();
        $drained = Diary::factory()->create(['member_id' => $member->getKey()]);
        $bystander = Member::factory()->create();
        $late = null;

        // Fires inside the drain's delete of $drained: after the enumeration, before the member lock.
        Diary::deleted(function (Diary $diary) use (&$late, $drained, $member, $bystander): void {
            if ($late === null && $diary->is($drained)) {
                $late = Diary::factory()->create(['member_id' => $member->getKey()]);
                $comment = DiaryComment::factory()->create(['diary_id' => $late->getKey()]);
                $late->reactions()->create(['member_id' => $bystander->getKey(), 'emoji' => "\u{1F44D}"]);
                $comment->reactions()->create(['member_id' => $bystander->getKey(), 'emoji' => "\u{1F44D}"]);
            }
        });

        $this->withdraw($member);

        $this->assertNotNull($late);
        $this->assertDatabaseMissing('diaries', ['id' => $late->getKey()]);
        $this->assertDatabaseCount('reactions', 0);
    }

    /** The comment stays with a null author, so what others put on it stays too. */
    public function test_keeps_the_reactions_on_the_members_comment_under_anothers_entry(): void
    {
        $member = Member::factory()->create();
        $comment = DiaryComment::factory()->create([
            'diary_id' => Diary::factory()->create()->getKey(),
            'member_id' => $member->getKey(),
        ]);
        $comment->reactions()->create(['member_id' => Member::factory()->create()->getKey(), 'emoji' => "\u{1F44D}"]);

        $this->withdraw($member);

        $this->assertDatabaseHas('diary_comments', ['id' => $comment->getKey(), 'member_id' => null]);
        $this->assertDatabaseHas('reactions', ['reactable_id' => $comment->getKey(), 'reactable_type' => 'diaryComment']);
    }

    public function test_retains_set_null_content_with_a_null_author(): void
    {
        $member = Member::factory()->create();
        $author = Member::factory()->create();

        // The withdrawing member's comment on someone else's diary stays (null author).
        $othersDiary = Diary::factory()->create(['member_id' => $author->getKey()]);
        $comment = DiaryComment::factory()->create([
            'diary_id' => $othersDiary->getKey(),
            'member_id' => $member->getKey(),
        ]);

        // A message they sent stays for the recipient's copy.
        $message = DirectMessage::factory()->create(['sender_id' => $member->getKey()]);
        $receipt = DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey()]);

        $this->withdraw($member);

        $this->assertDatabaseHas('diary_comments', ['id' => $comment->getKey(), 'member_id' => null]);
        $this->assertDatabaseHas('direct_messages', ['id' => $message->getKey(), 'sender_id' => null]);
        $this->assertModelExists($receipt);
    }

    public function test_sole_admin_community_with_other_members_hands_over_to_oldest(): void
    {
        $admin = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $admin->getKey(),
            'role' => GroupRole::Admin,
        ]);
        // Two ordinary members; the oldest membership row should be promoted.
        $oldest = GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'role' => GroupRole::Member,
        ]);
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'role' => GroupRole::Member,
        ]);

        $this->withdraw($admin);

        $this->assertModelExists($group);
        $oldest->refresh();
        $this->assertSame(GroupRole::Admin, $oldest->role);
    }

    public function test_sub_admin_is_not_treated_as_admin_and_is_promoted(): void
    {
        $admin = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $admin->getKey(),
            'role' => GroupRole::Admin,
        ]);
        // A SubAdmin is not an admin: with the sole Admin leaving, it must be promoted, not skipped.
        $subAdmin = GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'role' => GroupRole::SubAdmin,
        ]);

        $this->withdraw($admin);

        $this->assertModelExists($group);
        $subAdmin->refresh();
        $this->assertSame(GroupRole::Admin, $subAdmin->role);
    }

    public function test_sole_admin_community_with_no_other_members_is_deleted(): void
    {
        $admin = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $admin->getKey(),
            'role' => GroupRole::Admin,
        ]);

        $this->withdraw($admin);

        $this->assertModelMissing($group);
    }

    public function test_community_with_another_admin_is_kept_without_promotion(): void
    {
        $leaving = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $leaving->getKey(),
            'role' => GroupRole::Admin,
        ]);
        $other = GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'role' => GroupRole::Admin,
        ]);
        $nominee = GroupMember::factory()->create(['group_id' => $group->getKey(), 'role' => GroupRole::Member]);
        $group->forceFill(['pending_admin_member_id' => $nominee->member_id, 'pending_admin_note' => 'from the leaving admin'])->save();

        $this->withdraw($leaving);

        $this->assertModelExists($group);
        $other->refresh();
        $this->assertSame(GroupRole::Admin, $other->role); // unchanged
        $this->assertSame($nominee->member_id, $group->fresh()->pending_admin_member_id);
        $this->assertNull($group->fresh()->pending_admin_note);
    }

    public function test_an_admin_withdrawing_clears_their_transfer_so_it_cannot_demote_the_successor(): void
    {
        [$admin, $successor, $nominee] = Member::factory()->count(3)->create()->all();
        $group = Group::factory()->create();
        foreach ([[$admin, GroupRole::Admin], [$successor, GroupRole::Member], [$nominee, GroupRole::Member]] as [$member, $role]) {
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'role' => $role]);
        }
        app(RequestAdminTransfer::class)($admin, $group, $nominee, 'please take over');

        $this->withdraw($admin);

        $this->assertNull($group->fresh()->pending_admin_member_id);
        $this->assertNull($group->fresh()->pending_admin_note);
        $this->expectExceptionObject(new GroupActionException(GroupActionFailure::NoTransferPending));
        try {
            app(AcceptAdminTransfer::class)($nominee, $group);
        } finally {
            $this->assertSame(GroupRole::Admin, GroupMembership::roleOf($group, $successor));
            $this->assertSame(GroupRole::Member, GroupMembership::roleOf($group, $nominee));
        }
    }

    public function test_an_admin_withdrawing_clears_their_transfer_when_the_nominee_is_the_successor(): void
    {
        [$admin, $nominee, $other] = Member::factory()->count(3)->create()->all();
        $group = Group::factory()->create();
        foreach ([[$admin, GroupRole::Admin], [$nominee, GroupRole::Member], [$other, GroupRole::Member]] as [$member, $role]) {
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'role' => $role]);
        }
        app(RequestAdminTransfer::class)($admin, $group, $nominee);

        $this->withdraw($admin);

        $this->assertNull($group->fresh()->pending_admin_member_id);
        $this->assertSame(GroupRole::Admin, GroupMembership::roleOf($group, $nominee));
    }

    public function test_withdrawing_a_pending_nominee_clears_pending_and_removes_every_membership(): void
    {
        // The withdrawing member is a plain member of two groups and the admin-transfer nominee of one.
        $leaving = Member::factory()->create();

        $nominated = Group::factory()->create();
        $admin = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $nominated->getKey(), 'member_id' => $admin->getKey(), 'role' => GroupRole::Admin]);
        $seatA = GroupMember::factory()->create(['group_id' => $nominated->getKey(), 'member_id' => $leaving->getKey(), 'role' => GroupRole::Member]);
        $nominated->forceFill(['pending_admin_member_id' => $leaving->getKey()])->save();

        $other = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $other->getKey(), 'role' => GroupRole::Admin]);
        $seatB = GroupMember::factory()->create(['group_id' => $other->getKey(), 'member_id' => $leaving->getKey(), 'role' => GroupRole::Member]);

        $this->withdraw($leaving);

        $this->assertModelMissing($seatA);
        $this->assertModelMissing($seatB);
        $this->assertNull($nominated->fresh()->pending_admin_member_id);
        $this->assertModelExists($nominated);
        $this->assertModelExists($other);
    }

    public function test_a_membership_racing_in_mid_withdrawal_cannot_strand_a_community_admin_less(): void
    {
        // Without real concurrency: a one-shot listener on the diary purge phase makes B join C and
        // accept its sole-admin seat after the initial drain has run.
        $b = Member::factory()->create();
        Diary::factory()->create(['member_id' => $b->getKey()]);

        $group = Group::factory()->create(); // Open by default
        $a = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $a->getKey(), 'role' => GroupRole::Admin]);

        $injected = false;
        Diary::deleted(function () use (&$injected, $a, $b, $group): void {
            if ($injected) {
                return;
            }
            $injected = true;

            (new JoinGroup)($b, $group);
            (new RequestAdminTransfer)($a, $group, $b);
            (new AcceptAdminTransfer)($b, $group);
        });

        $this->withdraw($b);

        $this->assertTrue($injected, 'the mid-withdrawal join/transfer was never exercised');
        $this->assertDatabaseMissing('members', ['id' => $b->getKey()]);
        $this->assertDatabaseMissing('group_members', ['member_id' => $b->getKey()]);
        $this->assertNull($group->fresh()->pending_admin_member_id);

        $admins = GroupMember::query()
            ->where('group_id', $group->getKey())
            ->where('role', GroupRole::Admin->value)
            ->pluck('member_id');
        $this->assertSame([$a->getKey()], $admins->all());
    }

    public function test_a_group_joined_as_its_only_member_withdraws_goes_to_who_joined(): void
    {
        $leaving = Member::factory()->create();
        $joiner = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => $leaving->getKey()]);
        $joined = false;
        // Fired as the dissolve begins: the withdrawal has already found the group to have no one else.
        Event::listen(TransactionCommitted::class, function () use (&$joined, $joiner, $group): void {
            if (! $joined && collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains('function', 'handOverAdminGroups')) {
                $joined = true;
                (new JoinGroup)($joiner, $group);
            }
        });

        $this->withdraw($leaving);

        $this->assertTrue($joined);
        $this->assertModelMissing($leaving);
        $this->assertSame(
            [[$joiner->getKey(), GroupRole::Admin]],
            GroupMember::query()->where('group_id', $group->getKey())->get()->map(fn (GroupMember $seat): array => [$seat->member_id, $seat->role])->all(),
        );
    }

    public function test_primary_member_cannot_be_withdrawn(): void
    {
        $primary = Member::findOrFail(1);

        try {
            $this->withdraw($primary);
            $this->fail('Expected the primary member to be un-withdrawable.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertModelExists($primary);
    }

    public function test_a_withdrawal_another_one_overtook_reports_nothing(): void
    {
        $member = Member::factory()->create();
        $reported = 0;
        Event::listen(MemberWithdrawn::class, function () use (&$reported): void {
            $reported++;
        });
        $overtaken = false;
        DB::listen(function (QueryExecuted $query) use (&$overtaken, $member): void {
            if (! $overtaken && preg_match('/^select \* from .timeline_posts./', $query->sql) === 1) {
                $overtaken = true;
                $this->withdraw(Member::findOrFail($member->getKey()));
            }
        });

        $this->captureSecurityLog();
        $this->withdraw($member);

        $this->assertTrue($overtaken);
        $this->assertModelMissing($member);
        $this->assertOneSecurityEvent('member.withdrawn');
        $this->assertSame(1, $reported);
    }

    public function test_a_withdrawal_that_stopped_at_the_dissolve_dissolves_the_group_when_finished(): void
    {
        $member = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        $stops = true;
        Group::deleting(function () use (&$stops): void {
            if ($stops) {
                throw new RuntimeException('the process stopped');
            }
        });

        try {
            $this->withdraw($member);
            $this->fail('expected the dissolve to stop');
        } catch (RuntimeException) {
        }
        $this->assertModelExists($group);

        $stops = false;
        $this->withdraw($member->fresh());

        $this->assertModelMissing($group);
        $this->assertModelMissing($member);
    }

    public function test_the_start_ends_every_session_and_token(): void
    {
        $member = Member::factory()->create();
        $account = Member::factory()->aiAccount($member)->create();
        $bystander = Member::factory()->create();
        foreach ([$member, $account, $bystander] as $holder) {
            $holder->createToken('mcp', ['mcp:read']);
        }

        app(WithdrawMember::class)->start($member);

        $this->assertSame(1, (int) $member->fresh()->session_generation);
        $this->assertSame(0, $member->tokens()->count() + $account->tokens()->count());
        $this->assertSame(0, (int) $bystander->fresh()->session_generation);
        $this->assertSame(1, $bystander->tokens()->count());
    }

    public function test_purges_the_image_bytes_of_content_posted_after_the_drain(): void
    {
        $member = Member::factory()->create();
        $drained = Diary::factory()->create(['member_id' => $member->getKey()]);
        $files = [];
        Diary::deleted(function (Diary $diary) use (&$files, $drained, $member): void {
            if ($files === [] && $diary->is($drained)) {
                $late = Diary::factory()->create(['member_id' => $member->getKey()]);
                $comment = DiaryComment::factory()->create(['diary_id' => $late->getKey()]);
                $files[] = $this->imageOf($late);
                $files[] = $this->imageOf($comment);
            }
        });
        TimelinePost::factory()->create(['member_id' => $member->getKey()]);
        TimelinePost::deleted(function () use (&$files, $member): void {
            if (count($files) === 2) {
                $late = TimelinePost::factory()->create(['member_id' => $member->getKey()]);
                $files[] = $this->imageOf($late);
            }
        });
        $kept = $this->imageOf(DiaryComment::factory()->create(['member_id' => $member->getKey()]));

        $this->withdraw($member);

        $this->assertCount(3, $files);
        $this->assertSame([$kept], File::query()->pluck('id')->all());
    }

    public function test_a_session_store_that_fails_does_not_hold_back_the_report(): void
    {
        Event::fake([MemberWithdrawn::class]);
        Exceptions::fake();
        $member = Member::factory()->create();
        // On a connection of its own, which the start leaves alone: only the later delete fails.
        config(['session.driver' => 'database', 'session.table' => 'no_such_table', 'database.connections.sessions_elsewhere' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'session.connection' => 'sessions_elsewhere']);

        $this->captureSecurityLog();
        $this->withdraw($member);

        $this->assertModelMissing($member);
        Exceptions::assertReported(QueryException::class);
        $this->assertOneSecurityEvent('member.withdrawn');
        Event::assertDispatched(MemberWithdrawn::class);
    }

    /** A File as an upload leaves it, owned by the post. */
    private function imageOf(Diary|DiaryComment|TimelinePost $post): int
    {
        return (int) File::factory()->create(['related_entity_type' => $post->getMorphClass(), 'related_entity_id' => $post->getKey()])->getKey();
    }
}
