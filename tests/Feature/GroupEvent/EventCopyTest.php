<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\Actions\CreateEvent;
use App\Features\GroupEvent\Actions\DeleteEvent;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Files\FileStorage;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Support\BodyFormat;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/** A new event made from an earlier one of the same group. */
class EventCopyTest extends GroupEventTestCase
{
    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->modern();
        $this->author = $this->joined();
    }

    /** @param  list<UploadedFile>  $attachments */
    private function earlier(array $attachments = []): GroupEvent
    {
        return app(CreateEvent::class)($this->author, $this->group, $this->data(null,
            name: 'Monthly walk', body: 'Bring a camera.', open_time: '10:30', area: 'Ueno',
            capacity: 12, open_date_comment: 'rain or shine', application_deadline: '2026-10-11'), $attachments);
    }

    /** @param  array<string, mixed>  $input */
    private function copy(GroupEvent $of, array $input = [], ?Member $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->author)->post(route('group.events.store', $this->group), $this->form(['copy_of' => $of->getKey(), ...$input]));
    }

    private function newest(): GroupEvent
    {
        return GroupEvent::query()->latest('id')->firstOrFail();
    }

    private function plan(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('plan.txt', 'plan');
    }

    public function test_the_form_is_filled_with_everything_but_the_days(): void
    {
        $event = $this->earlier([$this->picture('map.png'), $this->plan()]);

        $props = $this->props($this->joined(), route('group.events.new', [$this->group, 'copy_of' => $event->getKey()]), 'group/event/edit');

        $this->assertNull($props['event']);
        ['images' => $images, 'files' => $files] = $props['copyOf'];
        $this->assertSame([1, 1], [count($images), count($files)]);
        $this->assertSame([
            'id' => $event->getKey(), 'name' => 'Monthly walk', 'body' => 'Bring a camera.', 'format' => 'plain', 'openDate' => '', 'openTime' => '10:30',
            'openDateComment' => 'rain or shine', 'area' => 'Ueno', 'applicationDeadline' => null, 'capacity' => 12, 'acceptsWaiting' => true, 'slots' => [], 'participantCount' => 0, 'hasPoll' => false, 'heldYearly' => false,
        ], array_diff_key($props['copyOf'], ['images' => 1, 'files' => 1]));
    }

    public function test_the_kept_attachments_get_bytes_of_their_own_and_nothing_else_comes_along(): void
    {
        $event = $this->earlier([$this->picture('map.png'), $this->plan()]);
        $event->participants()->attach($this->author);
        $this->comment($event, $this->author);

        $this->copy($event, ['copy_images' => [$event->images[1]->getKey()], 'images' => [$this->picture('new.png')]], $other = $this->joined())->assertSessionHasNoErrors();

        $copy = $this->newest();
        $this->assertSame($other->getKey(), $copy->member_id);
        $this->assertSame(['plan.txt', 'new.png'], $copy->images->map(fn ($image) => $image->file->original_filename)->all());
        $this->assertSame([0, 0], [$copy->participantCount(), $copy->comments()->count()]);
        $this->assertCount(2, $event->fresh()->images);

        app(DeleteEvent::class)($this->author, $event);
        $this->assertSame('plan', stream_get_contents(app(FileStorage::class)->readStream($copy->images[0]->file->fresh())));
    }

    public function test_the_copied_and_the_added_meet_the_same_limits_as_uploads(): void
    {
        $event = $this->earlier([$this->picture('1.png'), $this->picture('2.png')]);
        $ids = $event->images->modelKeys();

        $this->copy($event, ['copy_images' => $ids, 'images' => [$this->picture('3.png'), $this->picture('4.png')]])->assertSessionHasErrors('images');

        // GD reads no HEIC, which would turn the photo into a download.
        app(FileStorage::class)->writeStream($event->images[0]->file, fopen(base_path('tests/Fixtures/images/heic-gps-orientation.heic'), 'rb'));
        $this->copy($event, ['copy_images' => $ids])->assertSessionHasErrors('images');

        $this->assertSame(1, GroupEvent::count());
    }

    public function test_nothing_comes_from_another_group_or_another_event(): void
    {
        [$first, $second] = [$this->earlier([$this->picture()]), $this->earlier()];
        $this->copy($second, ['copy_images' => $first->images->modelKeys()])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->newest()->images);

        $this->group = Group::factory()->create();
        $stranger = $this->joined();
        $this->copy($first, ['copy_images' => $first->images->modelKeys()], $stranger)->assertSessionHasNoErrors();
        $this->assertCount(0, $this->newest()->images);
        foreach ([$first->getKey(), ['x']] as $id) {
            $this->get(route('group.events.new', [$this->group, 'copy_of' => $id]))->assertNotFound();
        }
    }

    public function test_what_has_gone_since_the_form_was_opened_is_left_out(): void
    {
        $event = $this->earlier([$this->picture()]);
        $input = ['copy_images' => $event->images->modelKeys()];

        app(FileStorage::class)->delete($event->images[0]->file);
        $this->copy($event, $input)->assertSessionHasNoErrors();
        $this->assertCount(0, $this->newest()->images);

        app(DeleteEvent::class)($this->author, $event);
        $this->copy($event, ['name' => 'Next walk', ...$input])->assertSessionHasNoErrors();
        $this->assertSame('Next walk', $this->newest()->name);
        $this->assertCount(0, $this->newest()->images);

        // Nor does a body from OpenPNE 3 lose its format with the event it came from.
        $this->copy($event, ['format' => 'op3'])->assertSessionHasNoErrors();
        $this->assertSame(BodyFormat::Op3, $this->newest()->format);
    }

    public function test_it_is_offered_to_whoever_may_post_there(): void
    {
        $page = route('group.events.show', $this->earlier());

        $this->assertTrue($this->props($this->joined(), $page, 'group/event/show')['canCopy']);
        $this->group->update(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        $this->assertFalse($this->props($this->author, $page, 'group/event/show')['canCopy']);
    }
}
