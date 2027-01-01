<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\GroupRole;
use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\Post\Exceptions\PostActionException;
use App\Features\Post\Exceptions\PostActionFailure;
use App\Files\FileStorage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\MemoryFileStorage;
use Tests\TestCase;

/**
 * What keeps these tests quick, and what a new one here follows:
 *
 * - A page costs 10 ms and a row 0.4 ms. A page is asked for once for each reader who sees it
 *   differently, and one test says everything about what came back.
 * - A rule that is a function of its arguments (access, recipients, lists, threads) is asked directly.
 *   The routes are asked only whether they apply it.
 * - The clock stands at NOON. Nothing waits, and nothing depends on the day the suite runs.
 */
abstract class GroupEventTestCase extends TestCase
{
    use RefreshDatabase;

    protected const string NOON = '2026-10-10 12:00:00';

    protected Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::NOON);
        $this->group = Group::factory()->create(['name' => 'Hikers']);
    }

    protected function modern(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function joined(GroupRole $role = GroupRole::Member, ?Group $group = null, array $attributes = []): Member
    {
        $member = Member::factory()->create($attributes);
        GroupMember::factory()->create(['group_id' => ($group ?? $this->group)->getKey(), 'member_id' => $member->getKey(), 'role' => $role]);

        return $member;
    }

    protected function leave(Member $member): void
    {
        GroupMember::query()->where('member_id', $member->getKey())->delete();
    }

    protected function block(Member $blocker, Member $blocked): void
    {
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $blocked->getKey(), 'created_at' => now()]);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function event(array $attributes = []): GroupEvent
    {
        return GroupEvent::factory()->create(['group_id' => $this->group->getKey(), ...$attributes]);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function comment(GroupEvent $event, ?Member $by, array $attributes = []): GroupEventComment
    {
        return GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'member_id' => $by?->getKey(), ...$attributes]);
    }

    /**
     * The form as a member sends it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function form(array $overrides = []): array
    {
        return [
            'name' => 'Morning run',
            'body' => 'Meet at the gate.',
            'open_date' => '2026-10-17',
            'open_date_comment' => 'Rain or shine',
            'area' => 'Yoyogi Park',
            ...$overrides,
        ];
    }

    /** The form as the action takes it, with the event's own values where nothing else is given. */
    protected function data(?GroupEvent $event = null, mixed ...$overrides): GroupEventFormData
    {
        return new GroupEventFormData(...[
            'name' => $event->name ?? 'Event',
            'body' => $event->body ?? 'Body',
            'open_date' => $event?->open_date->format('Y-m-d') ?? '2026-10-17',
            'open_date_comment' => (string) $event?->open_date_comment,
            'area' => $event->area ?? 'Shibuya',
            'application_deadline' => $event?->application_deadline?->format('Y-m-d'),
            'capacity' => $event?->capacity,
            ...$overrides,
        ]);
    }

    /** @return array<string, mixed> what a Modern page was given */
    protected function props(Member $reader, string $url, string $component): array
    {
        $response = $this->actingAs($reader)->get($url)->assertInertia(fn ($page) => $page->component($component));

        return $response->viewData('page')['props'];
    }

    protected function assertRefused(GroupEventActionFailure|PostActionFailure $reason, callable $run): void
    {
        try {
            $run();
        } catch (GroupEventActionException|PostActionException $e) {
            $this->assertSame($reason, $e->reason);

            return;
        }
        $this->fail("expected a refusal [{$reason->value}]");
    }

    protected function picture(string $name = 'a.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 20, 20);
    }

    /** A storage outside the database, whose second write from here on fails. */
    protected function failTheSecondWrite(MemoryFileStorage $kept): void
    {
        $this->instance(FileStorage::class, new class($kept) implements FileStorage
        {
            private int $writes = 0;

            public function __construct(private readonly MemoryFileStorage $kept) {}

            public function writeStream(File $file, $stream): void
            {
                if (++$this->writes === 2) {
                    throw new RuntimeException('disk full');
                }
                $this->kept->writeStream($file, $stream);
            }

            public function readStream(File $file)
            {
                return $this->kept->readStream($file);
            }

            public function delete(File $file): void
            {
                $this->kept->delete($file);
            }

            public function exists(File $file): bool
            {
                return $this->kept->exists($file);
            }
        });
    }
}
