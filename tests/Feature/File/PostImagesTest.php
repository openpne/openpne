<?php

declare(strict_types=1);

namespace Tests\Feature\File;

use App\Features\Group\Actions\UpdateGroup;
use App\Features\Group\Data\GroupFormData;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\Actions\RemoveAvatar;
use App\Features\Member\Actions\SetAvatar;
use App\Files\FileStorage;
use App\Files\ImageCache;
use App\Files\PostImages;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class PostImagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('image_cache');
    }

    public function test_an_after_commit_callback_that_throws_leaves_the_committed_picture(): void
    {
        $file = null;

        $this->swallow(function () use (&$file): void {
            app(PostImages::class)->compensating(function (callable $store) use (&$file): void {
                DB::transaction(fn () => DB::afterCommit(fn () => throw new RuntimeException('the queue is gone')));
                $file = $store($this->image(), 'diary', 1);
            });
        });

        $this->assertDatabaseHas('files', ['id' => $file->getKey()]);
        $this->assertTrue(app(FileStorage::class)->exists($file));
        $this->assertTrue(app(ImageCache::class)->hasCanonical($file));
    }

    public function test_a_failure_in_the_work_undoes_what_it_stored(): void
    {
        $file = null;

        $this->swallow(function () use (&$file): void {
            app(PostImages::class)->compensating(function (callable $store) use (&$file): never {
                $file = $store($this->image(), 'diary', 1);
                throw new RuntimeException('the post failed');
            });
        });

        $this->assertDatabaseMissing('files', ['id' => $file->getKey()]);
        $this->assertFalse(app(ImageCache::class)->hasCanonical($file));
    }

    public function test_a_rollback_around_the_finished_work_undoes_what_it_stored(): void
    {
        $file = null;

        $this->swallow(function () use (&$file): void {
            DB::transaction(function () use (&$file): never {
                $file = app(PostImages::class)->compensating(fn (callable $store): File => $store($this->image(), 'diary', 1));
                $this->assertTrue(app(ImageCache::class)->hasCanonical($file));
                throw new RuntimeException('the outer work failed');
            });
        });

        $this->assertDatabaseMissing('files', ['id' => $file->getKey()]);
        $this->assertFalse(app(ImageCache::class)->hasCanonical($file));
    }

    #[TestWith(['replaced avatar'])]
    #[TestWith(['removed avatar'])]
    #[TestWith(['removed group picture'])]
    public function test_an_old_picture_goes_only_with_the_outermost_commit(string $change): void
    {
        $member = Member::factory()->create();
        app(SetAvatar::class)($member, $this->image());
        $group = Group::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        $form = new GroupFormData('Hiking', 'desc', JoinPolicy::Approval, null, true, TopicReadAccess::Everyone, TopicPostAuthority::Members);
        app(UpdateGroup::class)($member, $group, $form, $this->image());

        [$file, $apply] = match ($change) {
            'replaced avatar' => [$member->fresh()->avatar->file, fn () => app(SetAvatar::class)($member, $this->image())],
            'removed avatar' => [$member->fresh()->avatar->file, fn () => app(RemoveAvatar::class)($member)],
            'removed group picture' => [$group->fresh()->image, fn () => app(UpdateGroup::class)($member, $group, $form, null, true)],
        };

        $this->swallow(fn () => DB::transaction(function () use ($apply): never {
            $apply();
            throw new RuntimeException('the outer work failed');
        }));
        $this->assertDatabaseHas('files', ['id' => $file->getKey()]);
        $this->assertTrue(app(ImageCache::class)->hasCanonical($file));

        $apply();
        $this->assertDatabaseMissing('files', ['id' => $file->getKey()]);
        $this->assertFalse(app(ImageCache::class)->hasCanonical($file));
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->image('a.png', 40, 20);
    }

    private function swallow(Closure $work): void
    {
        try {
            $work();
            $this->fail('Nothing was thrown.');
        } catch (RuntimeException) {
        }
    }
}
