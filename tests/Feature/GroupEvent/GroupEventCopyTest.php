<?php

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\Actions\DeleteEvent;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Files\FileStorage;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\BodyFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class GroupEventCopyTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default']);
        $this->group = Group::factory()->create();
        $this->author = $this->joined($this->group);
    }

    private function joined(Group $group): Member
    {
        $member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    /** @param  array<string, mixed>  $overrides */
    private function submit(Member $member, array $overrides = []): TestResponse
    {
        return $this->actingAs($member)->post(route('group.events.store', $this->group), [
            'name' => 'Monthly walk',
            'body' => 'Bring a camera.',
            'open_date' => now()->addWeek()->format('Y-m-d'),
            'open_time' => '10:30',
            'area' => 'Ueno',
            ...$overrides,
        ]);
    }

    /** @param  list<UploadedFile>  $images */
    private function earlier(array $images = []): GroupEvent
    {
        $this->submit($this->author, ['images' => $images, 'capacity' => 12, 'open_date_comment' => 'rain or shine', 'application_deadline' => now()->addDay()->format('Y-m-d')])->assertSessionHasNoErrors();

        return GroupEvent::query()->latest('id')->firstOrFail();
    }

    private function newest(): GroupEvent
    {
        return GroupEvent::query()->latest('id')->firstOrFail();
    }

    public function test_the_form_is_filled_with_everything_but_the_days(): void
    {
        $event = $this->earlier([UploadedFile::fake()->image('map.png', 20, 20), UploadedFile::fake()->createWithContent('plan.txt', 'plan')]);

        $this->actingAs($this->joined($this->group))
            ->get(route('group.events.new', [$this->group, 'copy_of' => $event->getKey()]))
            ->assertInertia(fn ($page) => $page
                ->component('group/event/edit')
                ->where('event', null)
                ->where('copyOf.id', $event->getKey())
                ->where('copyOf.name', 'Monthly walk')
                ->where('copyOf.body', 'Bring a camera.')
                ->where('copyOf.openDate', '')
                ->where('copyOf.applicationDeadline', null)
                ->where('copyOf.openTime', '10:30')
                ->where('copyOf.openDateComment', 'rain or shine')
                ->where('copyOf.area', 'Ueno')
                ->where('copyOf.capacity', 12)
                ->where('copyOf.hasPoll', false)
                ->has('copyOf.images', 1)
                ->has('copyOf.files', 1));
    }

    public function test_the_kept_attachments_get_bytes_of_their_own_and_nothing_else_comes_along(): void
    {
        $event = $this->earlier([UploadedFile::fake()->image('map.png', 20, 20), UploadedFile::fake()->createWithContent('plan.txt', 'plan')]);
        $event->participants()->attach($this->author);
        GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'member_id' => $this->author->getKey()]);
        $other = $this->joined($this->group);

        $this->submit($other, [
            'copy_of' => $event->getKey(),
            'copy_images' => [$event->images[1]->getKey()],
            'images' => [UploadedFile::fake()->image('new.png', 30, 30)],
        ])->assertSessionHasNoErrors();

        $copy = $this->newest();
        $this->assertSame($other->getKey(), $copy->member_id);
        $this->assertSame(['plan.txt', 'new.png'], $copy->images->map(fn ($image) => $image->file->original_filename)->all());
        $this->assertSame(0, $copy->participantCount());
        $this->assertSame(0, $copy->comments()->count());
        $this->assertCount(2, $event->fresh()->images);

        app(DeleteEvent::class)($this->author, $event);
        $this->assertSame('plan', stream_get_contents(app(FileStorage::class)->readStream($copy->images[0]->file->fresh())));
    }

    public function test_the_cap_counts_the_copied_and_the_added_together(): void
    {
        $event = $this->earlier([UploadedFile::fake()->image('1.png', 20, 20), UploadedFile::fake()->image('2.png', 20, 20)]);
        $before = GroupEvent::count();

        $this->submit($this->author, [
            'copy_of' => $event->getKey(),
            'copy_images' => $event->images->modelKeys(),
            'images' => [UploadedFile::fake()->image('3.png', 20, 20), UploadedFile::fake()->image('4.png', 20, 20)],
        ])->assertSessionHasErrors('images');

        $this->assertSame($before, GroupEvent::count());
    }

    public function test_an_event_of_another_group_is_neither_shown_nor_copied(): void
    {
        $event = $this->earlier([UploadedFile::fake()->image('secret.png', 20, 20)]);
        $images = $event->images->modelKeys();
        $this->group = Group::factory()->create();
        $stranger = $this->joined($this->group);

        $this->actingAs($stranger)->get(route('group.events.new', [$this->group, 'copy_of' => $event->getKey()]))->assertNotFound();
        $this->actingAs($stranger)->get(route('group.events.new', [$this->group, 'copy_of' => ['x']]))->assertNotFound();

        $this->submit($stranger, ['copy_of' => $event->getKey(), 'copy_images' => $images])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->newest()->images);
    }

    public function test_only_the_named_events_own_attachments_are_copied(): void
    {
        $first = $this->earlier([UploadedFile::fake()->image('first.png', 20, 20)]);
        $second = $this->earlier();

        $this->submit($this->author, ['copy_of' => $second->getKey(), 'copy_images' => $first->images->modelKeys()])->assertSessionHasNoErrors();

        $this->assertCount(0, $this->newest()->images);
    }

    public function test_an_event_deleted_meanwhile_costs_only_its_attachments(): void
    {
        $event = $this->earlier([UploadedFile::fake()->image('map.png', 20, 20)]);
        $images = $event->images->modelKeys();
        app(DeleteEvent::class)($this->author, $event);

        $this->submit($this->author, ['name' => 'Next walk', 'copy_of' => $event->getKey(), 'copy_images' => $images])->assertSessionHasNoErrors();

        $this->assertSame('Next walk', $this->newest()->name);
        $this->assertCount(0, $this->newest()->images);
    }

    public function test_an_attachment_whose_bytes_are_gone_is_left_out(): void
    {
        $event = $this->earlier([UploadedFile::fake()->image('map.png', 20, 20)]);
        app(FileStorage::class)->delete($event->images[0]->file);

        $this->submit($this->author, ['copy_of' => $event->getKey(), 'copy_images' => $event->images->modelKeys()])->assertSessionHasNoErrors();

        $this->assertCount(0, $this->newest()->images);
    }

    public function test_an_op3_body_stays_op3_even_when_its_event_is_gone(): void
    {
        $event = GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->author->getKey(), 'format' => BodyFormat::Op3]);
        app(DeleteEvent::class)($this->author, $event);

        $this->submit($this->author, ['copy_of' => $event->getKey(), 'format' => 'op3'])->assertSessionHasNoErrors();
        $this->assertSame(BodyFormat::Op3, $this->newest()->format);

        $this->submit($this->author, ['format' => 'op3'])->assertSessionHasErrors('format');
    }

    public function test_a_copied_attachment_meets_the_checks_of_an_upload(): void
    {
        $event = $this->earlier([UploadedFile::fake()->image('photo.png', 20, 20)]);
        $file = $event->images[0]->file;
        $heic = fopen(base_path('tests/Fixtures/images/heic-gps-orientation.heic'), 'rb');
        app(FileStorage::class)->writeStream($file, $heic);
        $before = GroupEvent::count();

        // GD reads no HEIC, which would turn the photo into a download.
        $this->submit($this->author, ['copy_of' => $event->getKey(), 'copy_images' => $event->images->modelKeys()])->assertSessionHasErrors('images');

        $this->assertSame($before, GroupEvent::count());
    }

    public function test_the_event_page_offers_it_to_whoever_may_post_there(): void
    {
        $event = $this->earlier();

        $this->actingAs($this->joined($this->group))->get(route('group.events.show', $event))->assertInertia(fn ($page) => $page->where('canCopy', true)->where('canEdit', false));
        $this->actingAs(Member::factory()->create())->get(route('group.events.show', $event))->assertInertia(fn ($page) => $page->where('canCopy', false));

        $this->group->update(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        $this->actingAs($this->author)->get(route('group.events.show', $event))->assertInertia(fn ($page) => $page->where('canCopy', false));
    }
}
