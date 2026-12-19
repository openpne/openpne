<?php

namespace Tests\Feature\Cover;

use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\Actions\SetGroupCover;
use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\GroupRole;
use App\Features\Member\Actions\SetMemberCover;
use App\Files\FileUploader;
use App\Files\ImageProcessingException;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupCover;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\MemberCover;
use App\Support\Feature;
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
        MemberCover::creating(fn () => throw new RuntimeException('row write failed'));

        try {
            app(SetMemberCover::class)($member, $this->image('new.png'));
            $this->fail('expected the row write to throw');
        } catch (RuntimeException) {
        }

        $this->assertTrue($member->fresh()->cover->file->is($old));
        $this->assertSame(1, $this->bytesOf($old));
        $this->assertSame($files, File::count());
        $this->assertSame(1, DB::table('file_bin')->count());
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
}
