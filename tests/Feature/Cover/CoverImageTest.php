<?php

namespace Tests\Feature\Cover;

use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\Actions\RemoveGroupCover;
use App\Features\Group\Actions\SetGroupCover;
use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\GroupRole;
use App\Features\Member\Actions\SetMemberCover;
use App\Files\FileStorage;
use App\Files\FileUploader;
use App\Files\ImageProcessingException;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupCover;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\MemberCover;
use App\Support\Feature;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class CoverImageTest extends TestCase
{
    use RefreshDatabase;

    private function image(string $name = 'c.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 30, 10);
    }

    /** @return array{Group, Member} */
    private function groupWithAdmin(): array
    {
        $group = Group::factory()->create();
        $admin = Member::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => $admin->getKey()]);

        return [$group, $admin];
    }

    private function bytesOf(File $file): int
    {
        return DB::table('file_bin')->where('file_id', $file->getKey())->count();
    }

    /** Byte deletes as a backend outside the database would see them: a rollback does not undo them. */
    private function recordDeletes(): \ArrayObject
    {
        $deleted = new \ArrayObject;
        $inner = app(FileStorage::class);
        $this->app->instance(FileStorage::class, new class($inner, $deleted) implements FileStorage
        {
            public function __construct(private FileStorage $inner, private \ArrayObject $deleted) {}

            public function writeStream(File $file, $stream): void
            {
                $this->inner->writeStream($file, $stream);
            }

            public function readStream(File $file)
            {
                return $this->inner->readStream($file);
            }

            public function delete(File $file): void
            {
                $this->deleted[] = $file->getKey();
                $this->inner->delete($file);
            }

            public function exists(File $file): bool
            {
                return $this->inner->exists($file);
            }
        });

        return $deleted;
    }

    public function test_a_member_sets_a_header_image_they_own(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->post(route('member.cover.update'), ['cover_image' => $this->image()])
            ->assertRedirect(route('member.avatar.edit'));

        $file = $member->fresh()->cover->file;
        $this->assertSame('member', $file->related_entity_type);
        $this->assertSame($member->getKey(), $file->related_entity_id);
        $this->assertNull($member->fresh()->avatar);
    }

    public function test_the_modern_editor_carries_the_header_preview(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $member = Member::factory()->create();
        app(SetMemberCover::class)($member, $this->image());

        $this->actingAs($member)->get(route('member.avatar.edit'))
            ->assertInertia(fn (Assert $page) => $page->component('member/avatar')
                ->where('cover.thumbnailUrl', fn (string $url) => str_contains($url, 'w750_h250_sq')));
    }

    public function test_replacing_purges_the_old_bytes(): void
    {
        $member = Member::factory()->create();
        app(SetMemberCover::class)($member, $this->image('one.png'));
        $old = $member->fresh()->cover->file;

        app(SetMemberCover::class)($member, $this->image('two.png'));

        $this->assertFalse($member->fresh()->cover->file->is($old));
        $this->assertNull(File::find($old->getKey()));
        $this->assertSame(0, $this->bytesOf($old));
    }

    public function test_a_failure_after_the_store_rolls_back_and_keeps_the_previous_header(): void
    {
        $member = Member::factory()->create();
        app(SetMemberCover::class)($member, $this->image('old.png'));
        $old = $member->fresh()->cover->file;
        $files = File::count();
        $deleted = $this->recordDeletes();
        $stored = [];
        File::created(function (File $file) use (&$stored) {
            $stored[] = $file->getKey();
        });
        MemberCover::creating(fn () => throw new RuntimeException('row write failed'));

        try {
            app(SetMemberCover::class)($member, $this->image('new.png'));
            $this->fail('expected the row write to throw');
        } catch (RuntimeException) {
        }

        $this->assertTrue($member->fresh()->cover->file->is($old));
        $this->assertSame($files, File::count());
        // The new bytes are undone through the storage, as a backend outside the database needs; the old are left.
        $this->assertCount(1, $stored);
        $this->assertSame($stored, (array) $deleted);
    }

    public function test_the_replaced_bytes_wait_for_the_outermost_commit(): void
    {
        $member = Member::factory()->create();
        app(SetMemberCover::class)($member, $this->image('old.png'));
        $old = $member->fresh()->cover->file;
        $deleted = $this->recordDeletes();

        try {
            DB::transaction(function () use ($member, $old, $deleted) {
                app(SetMemberCover::class)($member, $this->image('new.png'));
                $this->assertNotContains($old->getKey(), (array) $deleted);
                throw new RuntimeException('outer rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertTrue($member->fresh()->cover->file->is($old));
        $this->assertNotContains($old->getKey(), (array) $deleted);
    }

    public function test_the_removed_bytes_wait_for_the_outermost_commit(): void
    {
        [$group, $admin] = $this->groupWithAdmin();
        app(SetGroupCover::class)($admin, $group, $this->image());
        $file = $group->fresh()->cover->file;
        $deleted = $this->recordDeletes();

        try {
            DB::transaction(function () use ($admin, $group) {
                app(RemoveGroupCover::class)($admin, $group);
                throw new RuntimeException('outer rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertTrue($group->fresh()->cover->file->is($file));
        $this->assertNotContains($file->getKey(), (array) $deleted);
    }

    public function test_removing_clears_the_header_and_purges_its_bytes(): void
    {
        $member = Member::factory()->create();
        app(SetMemberCover::class)($member, $this->image());
        $file = $member->fresh()->cover->file;

        $this->actingAs($member)->delete(route('member.cover.destroy'))->assertRedirect(route('member.avatar.edit'));

        $this->assertNull($member->fresh()->cover);
        $this->assertNull(File::find($file->getKey()));
    }

    public function test_withdrawal_purges_the_header(): void
    {
        $member = Member::factory()->create();
        app(SetMemberCover::class)($member, $this->image());
        $file = $member->fresh()->cover->file;

        $member->delete();

        $this->assertNull(File::find($file->getKey()));
        $this->assertSame(0, $this->bytesOf($file));
    }

    public function test_deleting_the_file_in_the_admin_drops_the_header(): void
    {
        $member = Member::factory()->create();
        app(SetMemberCover::class)($member, $this->image());

        $member->fresh()->cover->file->delete();

        $this->assertNull($member->fresh()->cover);
    }

    public function test_a_non_image_is_refused_on_the_header_field(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)
            ->post(route('member.cover.update'), ['cover_image' => UploadedFile::fake()->create('a.txt', 1, 'text/plain')])
            ->assertSessionHasErrors('cover_image');
        $this->assertNull($member->fresh()->cover);
    }

    public function test_a_picture_the_processor_refuses_is_reported_on_the_header_field(): void
    {
        [$group, $admin] = $this->groupWithAdmin();
        $this->mock(FileUploader::class)->shouldReceive('store')->andThrow(new ImageProcessingException('bad'));

        $this->actingAs($admin)->post(route('group.cover.update', $group), ['cover_image' => $this->image()])
            ->assertSessionHasErrors('cover_image')
            ->assertSessionDoesntHaveErrors('image');
    }

    public function test_a_guest_cannot_set_a_header(): void
    {
        $this->post(route('member.cover.update'), ['cover_image' => $this->image()])->assertRedirect();
        $this->assertSame(0, MemberCover::count());
    }

    public function test_a_group_manager_sets_and_removes_the_group_header(): void
    {
        [$group, $admin] = $this->groupWithAdmin();

        $this->actingAs($admin)->post(route('group.cover.update', $group), ['cover_image' => $this->image()])
            ->assertRedirect(route('group.edit', ['id' => $group->getKey()]));
        $file = $group->fresh()->cover->file;
        $this->assertSame('group', $file->related_entity_type);
        $this->assertNull($group->fresh()->file_id);

        $this->actingAs($admin)->delete(route('group.cover.destroy', $group));
        $this->assertNull($group->fresh()->cover);
        $this->assertNull(File::find($file->getKey()));
    }

    public function test_a_plain_member_cannot_touch_the_group_header(): void
    {
        [$group] = $this->groupWithAdmin();
        $member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        $this->actingAs($member)->post(route('group.cover.update', $group), ['cover_image' => $this->image()])->assertNotFound();
        $this->actingAs($member)->delete(route('group.cover.destroy', $group))->assertNotFound();
        $this->assertSame(0, GroupCover::count());
    }

    public function test_a_manager_demoted_while_waiting_for_the_lock_is_refused_before_anything_is_stored(): void
    {
        [$group, $admin] = $this->groupWithAdmin();
        app(SetGroupCover::class)($admin, $group, $this->image('kept.png'));
        $kept = $group->fresh()->cover->file;
        $files = File::count();
        // The entry gate saw a manager; by the time the lock is held the role is gone.
        Gate::before(fn () => true);
        GroupMember::query()->where('member_id', $admin->getKey())->update(['role' => GroupRole::Member]);

        $this->actingAs($admin)->post(route('group.cover.update', $group), ['cover_image' => $this->image()])->assertNotFound();
        $this->actingAs($admin)->delete(route('group.cover.destroy', $group))->assertNotFound();

        $this->assertTrue($group->fresh()->cover->file->is($kept));
        $this->assertSame($files, File::count());
    }

    public function test_the_action_refuses_a_non_manager(): void
    {
        [$group] = $this->groupWithAdmin();

        $this->expectException(GroupActionException::class);

        app(SetGroupCover::class)(Member::factory()->create(), $group, $this->image());
    }

    public function test_the_group_header_paths_are_closed_with_the_group_feature(): void
    {
        [$group, $admin] = $this->groupWithAdmin();
        $this->setSnsSetting(Feature::Group->settingKey(), false);

        $this->actingAs($admin)->post(route('group.cover.update', $group), ['cover_image' => $this->image()])->assertNotFound();
        $this->actingAs($admin)->delete(route('group.cover.destroy', $group))->assertNotFound();
    }

    public function test_deleting_a_group_purges_its_header(): void
    {
        [$group, $admin] = $this->groupWithAdmin();
        app(SetGroupCover::class)($admin, $group, $this->image());
        $file = $group->fresh()->cover->file;

        app(DeleteGroup::class)->purge($group);

        $this->assertNull(File::find($file->getKey()));
        $this->assertSame(0, $this->bytesOf($file));
    }

    public function test_the_modern_group_editor_carries_the_header_preview(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        [$group, $admin] = $this->groupWithAdmin();
        app(SetGroupCover::class)($admin, $group, $this->image());

        $this->actingAs($admin)->get(route('group.edit', ['id' => $group->getKey()]))
            ->assertInertia(fn (Assert $page) => $page->component('community/edit')
                ->where('group.cover.thumbnailUrl', fn (string $url) => str_contains($url, 'w750_h250_sq')));
    }

    public function test_an_owner_gone_before_the_lock_leaves_no_file(): void
    {
        [$group, $admin] = $this->groupWithAdmin();
        $member = Member::factory()->create();
        $files = File::count();
        Group::whereKey($group->getKey())->delete();
        Member::whereKey($member->getKey())->delete();

        foreach ([fn () => app(SetGroupCover::class)($admin, $group, $this->image()), fn () => app(SetMemberCover::class)($member, $this->image())] as $set) {
            try {
                $set();
                $this->fail('expected the gone owner to be refused');
            } catch (ModelNotFoundException) {
            }
        }

        $this->assertSame($files, File::count());
    }

    public function test_a_viewer_the_owner_blocks_cannot_fetch_the_header(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        app(SetMemberCover::class)($owner, $this->image());
        $file = $owner->fresh()->cover->file;

        $this->actingAs($viewer)->get($file->url())->assertOk();
        DB::table('member_blocks')->insert(['blocker_id' => $owner->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);
        $this->actingAs($viewer)->get($file->url())->assertNotFound();
    }

    public function test_a_group_header_is_not_served_with_the_group_feature_off(): void
    {
        [$group, $admin] = $this->groupWithAdmin();
        app(SetGroupCover::class)($admin, $group, $this->image());
        $file = $group->fresh()->cover->file;

        $this->actingAs($admin)->get($file->url())->assertOk();
        $this->setSnsSetting(Feature::Group->settingKey(), false);
        $this->freshRequestState();
        $this->actingAs($admin)->get($file->url())->assertNotFound();
    }

    public function test_a_picture_the_processor_refuses_is_reported_on_the_member_header_field(): void
    {
        $member = Member::factory()->create();
        $this->mock(FileUploader::class)->shouldReceive('store')->andThrow(new ImageProcessingException('bad'));

        $this->actingAs($member)->post(route('member.cover.update'), ['cover_image' => $this->image()])
            ->assertSessionHasErrors('cover_image');
    }

    public function test_a_sub_admin_manages_the_group_header(): void
    {
        $group = Group::factory()->create();
        $sub = Member::factory()->create();
        GroupMember::factory()->subAdmin()->create(['group_id' => $group->getKey(), 'member_id' => $sub->getKey()]);

        $this->actingAs($sub)->post(route('group.cover.update', $group), ['cover_image' => $this->image()])->assertRedirect();
        $this->assertNotNull($group->fresh()->cover);
        $this->actingAs($sub)->delete(route('group.cover.destroy', $group))->assertRedirect();
        $this->assertNull($group->fresh()->cover);
    }
}
