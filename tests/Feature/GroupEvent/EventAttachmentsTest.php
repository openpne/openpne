<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\Actions\CreateEvent;
use App\Features\GroupEvent\Actions\CreateEventComment;
use App\Features\GroupEvent\Actions\DeleteEvent;
use App\Features\GroupEvent\Actions\DeleteEventComment;
use App\Features\GroupEvent\Actions\SubmitEventComment;
use App\Features\GroupEvent\Actions\UpdateEvent;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupTopic\TopicReadAccess;
use App\Files\FileStorage;
use App\Files\ImageEdit;
use App\Models\File;
use App\Models\GroupEvent;
use App\Models\Member;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\MemoryFileStorage;

/** Three slots for pictures and files, whose bytes live and die with the post. */
class EventAttachmentsTest extends GroupEventTestCase
{
    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = $this->joined();
        $this->actingAs($this->author);
    }

    private function eventWith(string ...$names): GroupEvent
    {
        return app(CreateEvent::class)($this->author, $this->group, $this->data(), array_map($this->picture(...), $names));
    }

    /** @return array<int, string> the names of the attachments by their slots */
    private function slots(GroupEvent $event): array
    {
        return $event->images()->with('file')->get()->mapWithKeys(fn ($image) => [$image->number => $image->file->original_filename])->all();
    }

    private function assertPurged(File $file): void
    {
        $this->assertModelMissing($file);
        $this->assertSame(0, DB::table('file_bin')->where('file_id', $file->getKey())->count());
    }

    private function assertDiskFull(callable $run): void
    {
        try {
            $run();
        } catch (RuntimeException $e) {
            $this->assertSame('disk full', $e->getMessage());

            return;
        }
        $this->fail('the failed write was not passed on');
    }

    public function test_an_event_and_a_comment_own_what_is_sent_with_them(): void
    {
        $this->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->post(route('group.events.store', $this->group), $this->form(['images' => [$this->picture('a.png'), UploadedFile::fake()->create('notes.txt', 10, 'text/plain')]]))->assertRedirect();
        $event = GroupEvent::sole();
        $this->assertSame([1 => 'a.png', 2 => 'notes.txt'], $this->slots($event));
        $file = $event->images[0]->file;
        $this->assertSame(['groupEvent', $event->getKey()], [$file->related_entity_type, $file->related_entity_id]);

        $this->post(route('group.events.comment.store', $event), ['body' => 'With a picture', 'comment' => '1', 'images' => [$this->picture()]])->assertRedirect(route('group.events.show', $event));
        $comment = $event->comments()->sole();
        $this->assertSame(['groupEventComment', $comment->getKey()], [$comment->images[0]->file->related_entity_type, $comment->images[0]->file->related_entity_id]);

        $this->get(route('group.events.show', $event))->assertOk()->assertSee('src="'.$file->thumbnailUrl(120, 120).'" alt="Image 1"', false)->assertSee($comment->images[0]->file->thumbnailUrl(120, 120), false);
        $this->get(route('group.events.edit', $event))->assertOk()->assertSeeInOrder([$file->thumbnailUrl(120, 120), 'name="remove_images[]"', 'value="'.$event->images[0]->getKey().'"'], false);

        // Read by whoever may read the event.
        $this->get($file->url())->assertOk();
        $this->actingAs(Member::factory()->create())->get($file->url())->assertNotFound();
    }

    public function test_what_is_deleted_takes_its_bytes_along(): void
    {
        $event = $this->eventWith('t.png');
        [$first, $second] = [app(CreateEventComment::class)($this->author, $event, 'x', [$this->picture()]), app(CreateEventComment::class)($this->author, $event, 'y', [$this->picture()])];
        $files = [$first->images()->sole()->file, $second->images()->sole()->file, $event->images()->sole()->file];

        app(DeleteEventComment::class)($this->author, $first->fresh());
        $this->assertPurged($files[0]);
        $this->assertModelExists($files[1]);

        app(DeleteEvent::class)($this->author, $event->fresh());
        $this->assertPurged($files[1]);
        $this->assertPurged($files[2]);
        $this->assertDatabaseCount('group_event_images', 0);
        $this->assertDatabaseCount('group_event_comment_images', 0);
    }

    public function test_an_edit_takes_out_and_adds_in_the_freed_slots(): void
    {
        $event = $this->eventWith('a.png', 'b.png');
        $other = $this->eventWith('theirs.png');
        $a = $event->images[0];
        $file = $a->file;
        $edit = fn (array $input) => $this->post(route('group.events.update', $event), $this->form($input));

        $edit(['name' => 'Renamed', 'remove_images' => [$other->images[0]->getKey()]])->assertRedirect(route('group.events.show', $event));
        $this->assertSame('Renamed', $event->fresh()->name);
        $this->assertSame([1 => 'a.png', 2 => 'b.png'], $this->slots($event));
        $this->assertSame([1 => 'theirs.png'], $this->slots($other));

        $edit(['images' => [$this->picture('c.png')]])->assertSessionHasNoErrors();
        $this->assertSame([1 => 'a.png', 2 => 'b.png', 3 => 'c.png'], $this->slots($event));

        $edit(['remove_images' => [$a->getKey()]])->assertSessionHasNoErrors();
        $this->assertSame([2 => 'b.png', 3 => 'c.png'], $this->slots($event));
        $this->assertPurged($file);

        $edit(['remove_images' => [$event->images()->where('number', 3)->value('id')], 'images' => [$this->picture('d.png'), $this->picture('e.png')]])->assertSessionHasNoErrors();
        $this->assertSame([1 => 'd.png', 2 => 'b.png', 3 => 'e.png'], $this->slots($event));
    }

    public function test_three_are_the_most(): void
    {
        $this->post(route('group.events.store', $this->group), $this->form(['images' => array_map($this->picture(...), ['1.png', '2.png', '3.png', '4.png'])]))->assertSessionHasErrors('images');
        $this->assertDatabaseCount('group_events', 0);

        $full = $this->eventWith('1.png', '2.png', '3.png');
        $this->post(route('group.events.update', $full), $this->form(['images' => [$this->picture()]]))->assertSessionHasErrors('images');
        // One named twice is one taken out.
        $id = $full->images[0]->getKey();
        $this->post(route('group.events.update', $full), $this->form(['remove_images' => [$id, $id], 'images' => [$this->picture(), $this->picture()]]))->assertSessionHasErrors('images');
        $this->assertSame('Event', $full->fresh()->name);
        $this->assertSame([1 => '1.png', 2 => '2.png', 3 => '3.png'], $this->slots($full));

        // Two edits at once can both pass the form; the action counts again.
        $this->assertRefused(GroupEventActionFailure::TooManyImages, fn () => app(UpdateEvent::class)($this->author, $full, $this->data(), ImageEdit::of([$this->picture()])));
    }

    public function test_a_write_that_fails_midway_leaves_everything_as_it_was(): void
    {
        $this->instance(FileStorage::class, $kept = new MemoryFileStorage);
        $event = $this->eventWith('keep.png');
        $before = [$this->slots($event), $kept->names()];
        $two = fn (): array => [$this->picture('1.png'), $this->picture('2.png')];

        $attempts = [
            'a new event' => fn () => app(CreateEvent::class)($this->author, $this->group, $this->data(), $two()),
            'an edit' => fn () => app(UpdateEvent::class)($this->author, $event->fresh(), $this->data(null, name: 'Edited'), ImageEdit::of($two(), [$event->images[0]->getKey()])),
            'joining with a comment' => fn () => app(SubmitEventComment::class)($this->author, $event, 'Count me in!', $two(), true),
        ];
        foreach ($attempts as $name => $attempt) {
            $this->failTheSecondWrite($kept);
            $this->assertDiskFull($attempt);

            $this->assertSame($before, [$this->slots($event), $kept->names()], $name);
            $this->assertSame(['Event'], GroupEvent::pluck('name')->all(), $name);
            $this->assertDatabaseCount('files', 1);
            $this->assertDatabaseCount('group_event_comments', 0);
            $this->assertSame(0, $event->participantCount(), $name);
        }
    }
}
