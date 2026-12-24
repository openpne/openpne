<?php

namespace Tests\Feature\File;

use App\Models\File;
use App\Models\Member;
use App\Models\MemberImage;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Exercised through the Gate, so the morph map and the policy registration are covered too.
 */
class FilePolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_view_their_own_member_image(): void
    {
        $owner = Member::factory()->create();
        $file = $this->memberImage($owner);

        $this->assertTrue(Gate::forUser($owner)->allows('view', $file));
    }

    public function test_another_member_can_view_a_member_image(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();

        $this->assertTrue(Gate::forUser($viewer)->allows('view', $this->memberImage($owner)));
    }

    public function test_a_member_blocked_by_the_owner_cannot_view_the_image(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $owner->blocksMade()->attach($viewer, ['created_at' => now()]);

        $this->assertFalse(Gate::forUser($viewer)->allows('view', $this->memberImage($owner)));
    }

    public function test_a_member_who_blocked_the_owner_can_still_view_it(): void
    {
        // ownerBlocksViewer is one-way: the viewer blocking the owner does not hide
        // the owner's content from the viewer.
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $viewer->blocksMade()->attach($owner, ['created_at' => now()]);

        $this->assertTrue(Gate::forUser($viewer)->allows('view', $this->memberImage($owner)));
    }

    public function test_unlinked_file_is_denied(): void
    {
        $file = File::factory()->create(['related_entity_type' => null, 'related_entity_id' => null]);

        $this->assertFalse(Gate::forUser(Member::factory()->create())->allows('view', $file));
    }

    public function test_unknown_owner_type_is_denied(): void
    {
        $file = File::factory()->create(['related_entity_type' => 'widget', 'related_entity_id' => 1]);

        $this->assertFalse(Gate::forUser(Member::factory()->create())->allows('view', $file));
    }

    public function test_image_of_a_deleted_owner_is_denied(): void
    {
        $owner = Member::factory()->create();
        $file = $this->memberImage($owner);
        $owner->delete();

        $this->assertFalse(Gate::forUser(Member::factory()->create())->allows('view', $file));
    }

    public function test_explicit_public_file_is_guest_readable(): void
    {
        // An admin-uploaded asset: no owner, explicit_visibility='public' → served to anyone.
        $file = File::factory()->create([
            'related_entity_type' => null,
            'related_entity_id' => null,
            'explicit_visibility' => File::VISIBILITY_PUBLIC,
        ]);

        $this->assertTrue(Gate::forUser(null)->allows('view', $file));
    }

    public function test_non_public_explicit_visibility_does_not_open_an_unlinked_file(): void
    {
        // Only the literal 'public' opens an ownerless file; any other value falls through to the
        // fail-closed owner resolution (the override is itself fail-closed).
        $file = File::factory()->create([
            'related_entity_type' => null,
            'related_entity_id' => null,
            'explicit_visibility' => 'friends',
        ]);

        $this->assertFalse(Gate::forUser(Member::factory()->create())->allows('view', $file));
    }

    // Without the morph alias and the FilePolicy branch these fetches would fail closed to 404.

    public function test_members_post_image_is_visible_to_any_member(): void
    {
        $owner = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $owner->getKey()]); // Members

        $this->assertTrue(Gate::forUser(Member::factory()->create())->allows('view', $this->postImage($post)));
    }

    public function test_friends_post_image_is_hidden_from_a_non_friend(): void
    {
        $owner = Member::factory()->create();
        $post = TimelinePost::factory()->friends()->create(['member_id' => $owner->getKey()]);

        $this->assertFalse(Gate::forUser(Member::factory()->create())->allows('view', $this->postImage($post)));
    }

    public function test_post_image_is_hidden_when_owner_blocks_viewer(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        DB::table('member_blocks')->insert(['blocker_id' => $owner->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);
        $post = TimelinePost::factory()->create(['member_id' => $owner->getKey()]);

        $this->assertFalse(Gate::forUser($viewer)->allows('view', $this->postImage($post)));
    }

    public function test_a_reply_image_is_seen_by_whoever_may_read_the_thread_less_those_the_replier_blocks(): void
    {
        [$author, $replier, $friendOfReplier, $blockedByAuthor, $blockedByReplier] = Member::factory()->count(5)->create()->all();
        DB::table('friendships')->insert(array_map(
            fn (array $pair): array => ['member_id' => $pair[0]->getKey(), 'friend_id' => $pair[1]->getKey(), 'created_at' => now()],
            [[$author, $replier], [$replier, $author], [$replier, $friendOfReplier], [$friendOfReplier, $replier]],
        ));
        $author->blocksMade()->attach($blockedByAuthor, ['created_at' => now()]);
        $replier->blocksMade()->attach($blockedByReplier, ['created_at' => now()]);
        $reply = fn (TimelinePost $root): File => $this->postImage(TimelinePost::factory()->replyTo($root)->create(['member_id' => $replier->getKey()]));
        $members = $reply(TimelinePost::factory()->create(['member_id' => $author->getKey()]));
        $friends = $reply(TimelinePost::factory()->friends()->create(['member_id' => $author->getKey()]));
        $private = $reply(TimelinePost::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Private]));

        $readers = fn (File $image): array => array_keys(array_filter(
            ['author' => $author, 'replier' => $replier, 'friendOfReplier' => $friendOfReplier, 'blockedByAuthor' => $blockedByAuthor, 'blockedByReplier' => $blockedByReplier],
            fn (Member $viewer): bool => Gate::forUser($viewer)->allows('view', $image),
        ));

        $this->assertSame(['author', 'replier', 'friendOfReplier'], $readers($members));
        $this->assertSame(['author', 'replier'], $readers($friends));
        $this->assertSame(['author'], $readers($private));
        $this->assertFalse(Gate::forUser(null)->allows('view', $members));
    }

    public function test_open_post_image_is_guest_readable_only_while_the_sns_allows_web_public(): void
    {
        // The image is fetched by URL, so the SnsSetting has to gate the policy itself: switching
        // web-public posting off must stop the bytes, not merely the audience option on the form.
        $owner = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $owner->getKey(), 'visibility' => Visibility::Open]);
        $image = $this->postImage($post);

        $this->assertFalse(Gate::forUser(null)->allows('view', $image));

        $this->setSnsSetting(SnsSettingKey::TimelineAllowWebPublic, true);
        $this->assertTrue(Gate::forUser(null)->allows('view', $image));
    }

    public function test_a_member_avatar_is_guest_readable(): void
    {
        // OpenPNE 3 put no login in front of image delivery, and a web-public profile or diary
        // shows its author's avatar.
        $this->assertTrue(Gate::forUser(null)->allows('view', $this->memberImage(Member::factory()->create())));
    }

    public function test_a_member_owned_file_that_is_not_the_avatar_needs_a_login(): void
    {
        // An OpenPNE 3 upload-plugin file: readable by any member the owner does not block, never by a guest.
        $owner = Member::factory()->create();
        $upload = File::factory()->create(['type' => 'application/pdf', 'related_entity_type' => 'member', 'related_entity_id' => $owner->getKey()]);
        $blocked = Member::factory()->create();
        $owner->blocksMade()->attach($blocked, ['created_at' => now()]);

        $this->assertFalse(Gate::forUser(null)->allows('view', $upload));
        $this->assertTrue(Gate::forUser(Member::factory()->create())->allows('view', $upload));
        $this->assertTrue(Gate::forUser($owner)->allows('view', $upload));
        $this->assertFalse(Gate::forUser($blocked)->allows('view', $upload));
    }

    public function test_an_owners_avatar_does_not_open_their_other_files_to_a_guest(): void
    {
        // The check is on the file, not on whether the owner has an avatar at all.
        $owner = Member::factory()->create();
        $avatar = $this->memberImage($owner);
        $upload = File::factory()->create(['type' => 'application/pdf', 'related_entity_type' => 'member', 'related_entity_id' => $owner->getKey()]);

        $this->assertTrue(Gate::forUser(null)->allows('view', $avatar));
        $this->assertFalse(Gate::forUser(null)->allows('view', $upload));
    }

    private function memberImage(Member $owner): File
    {
        $file = File::factory()->create([
            'type' => 'image/png',
            'related_entity_type' => 'member',
            'related_entity_id' => $owner->getKey(),
        ]);
        MemberImage::query()->create(['member_id' => $owner->getKey(), 'file_id' => $file->getKey()]);

        return $file;
    }

    private function postImage(TimelinePost $post): File
    {
        return File::factory()->create([
            'type' => 'image/png',
            'related_entity_type' => 'timelinePost',
            'related_entity_id' => $post->getKey(),
        ]);
    }
}
