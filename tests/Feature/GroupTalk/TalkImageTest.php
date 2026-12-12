<?php

namespace Tests\Feature\GroupTalk;

use App\Features\Group\Actions\DeleteGroup;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\Actions\DeleteGroupMessage;
use App\Features\GroupTopic\TopicReadAccess;
use App\Files\DiskFileStorage;
use App\Files\FileStorage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class TalkImageTest extends TalkTestCase
{
    private function upload(string $name = 'shot.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 40, 40);
    }

    private function attachedFile(GroupMessage $message): ?File
    {
        return $message->images()->with('file')->first()?->file;
    }

    /** @return list<File> */
    private function attachedFiles(GroupMessage $message): array
    {
        return $message->images()->with('file')->orderBy('number')->get()->pluck('file')->filter()->values()->all();
    }

    public function test_a_message_can_carry_an_image(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", ['body' => 'look at this', 'images' => [$this->upload()]])
            ->assertCreated()
            ->json('id');

        $message = GroupMessage::findOrFail($id);
        $this->assertDatabaseHas('group_message_images', ['group_message_id' => $id, 'number' => 1]);
        $this->assertNotNull($this->attachedFile($message));
        $this->assertSame('groupMessage', $this->attachedFile($message)->related_entity_type);
    }

    /**
     * A tab open across the deploy keeps sending the single-image wire, and its attachment must land
     * rather than be dropped with a 201.
     */
    public function test_the_legacy_single_image_wire_still_attaches(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", ['body' => 'from the old tab', 'image' => $this->upload()])
            ->assertCreated()
            ->json('id');

        $message = GroupMessage::findOrFail($id);
        $this->assertDatabaseHas('group_message_images', ['group_message_id' => $id, 'number' => 1]);
        $this->assertNotNull($this->attachedFile($message));
    }

    public function test_the_two_wires_refuse_to_combine(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", [
                'body' => 'both at once',
                'image' => $this->upload(),
                'images' => [$this->upload('other.png')],
            ])
            ->assertStatus(422)->assertJsonValidationErrors('image');

        $this->assertDatabaseCount('group_messages', 0);
        $this->assertDatabaseCount('files', 0);
    }

    /** Slots are the pick order, not the order the storage backend happened to answer in. */
    public function test_three_images_land_in_slots_one_to_three_in_pick_order(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", [
                'body' => 'look at these',
                'images' => [$this->upload('first.png'), $this->upload('second.png'), $this->upload('third.png')],
            ])
            ->assertCreated()
            ->json('id');

        $names = GroupMessage::findOrFail($id)->images()->with('file')->orderBy('number')->get()
            ->map(fn ($image) => $image->file?->original_filename)
            ->all();

        $this->assertSame(['first.png', 'second.png', 'third.png'], $names);
        $this->assertSame([1, 2, 3], GroupMessage::findOrFail($id)->images()->orderBy('number')->pluck('number')->all());
    }

    public function test_a_fourth_image_takes_the_whole_message_down(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $this->actingAs($author)
            ->postJson("/groups/{$group->getKey()}/talk", [
                'body' => 'look',
                'images' => [$this->upload(), $this->upload(), $this->upload(), $this->upload()],
            ])
            ->assertJsonValidationErrorFor('images');

        $this->assertDatabaseCount('group_messages', 0);
        $this->assertDatabaseCount('group_message_images', 0);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_the_cursor_still_advances_when_an_image_rides_along(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", ['body' => 'look', 'images' => [$this->upload()]])
            ->assertCreated()
            ->json('id');

        $cursor = DB::table('group_members')
            ->where('group_id', $group->getKey())->where('member_id', $author->getKey())
            ->value('talk_read_message_id');

        $this->assertSame((int) $id, (int) $cursor);
    }

    public function test_the_serializer_ships_the_image(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $this->actingAs($author)->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", ['body' => 'look', 'images' => [$this->upload()]]);

        $this->actingAs($author)->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page
                ->has('page.messages.0.images', 1)
                ->has('page.messages.0.images.0.url')
                ->has('page.messages.0.images.0.thumbnailUrl'));
    }

    public function test_the_serializer_ships_the_fit_sources_and_the_uploaded_size(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $this->actingAs($author)->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", ['body' => 'look', 'images' => [$this->upload()]]);

        $this->actingAs($author)->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page
                ->has('page.messages.0.images.0.fitSources', 3)
                ->has('page.messages.0.images.0.cropSources.tall', 2)
                ->has('page.messages.0.images.0.cropSources.wide', 2)
                // The upload recorded the size, so the client can reserve the box before the bytes.
                ->where('page.messages.0.images.0.width', 40)
                ->where('page.messages.0.images.0.height', 40));
    }

    /** The write's own response is what the composer appends, so it has to carry the same list. */
    public function test_the_write_response_ships_all_three_in_slot_order(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $response = $this->actingAs($author)
            ->postJson("/groups/{$group->getKey()}/talk", [
                'body' => 'look',
                'images' => [$this->upload('a.png'), $this->upload('b.png'), $this->upload('c.png')],
            ])
            ->assertCreated();

        $response->assertJsonCount(3, 'images');
        $ids = $response->json('images.*.id');
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertSame(
            $this->attachedFiles(GroupMessage::findOrFail($response->json('id')))[0]->url(),
            $response->json('images.0.url'),
        );
    }

    public function test_a_message_without_an_image_ships_an_empty_list(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        $this->actingAs($author)->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page->where('page.messages.0.images', []));
    }

    /**
     * Driven against a real disk backend, the only one where the row and the bytes can come apart:
     * asserting over `files` rows alone would pass with no compensation at all.
     */
    public function test_a_failure_after_the_bytes_are_stored_leaves_no_message_and_no_bytes(): void
    {
        config(['openpne.files.disk' => 'local']);
        Storage::fake('local');
        $real = new DiskFileStorage('local');
        $this->instance(FileStorage::class, Mockery::mock(FileStorage::class, function ($mock) use ($real) {
            $mock->shouldReceive('writeStream')->andReturnUsing(fn ($file, $stream) => $real->writeStream($file, $stream));
            $mock->shouldReceive('delete')->andReturnUsing(fn ($file) => $real->delete($file));
            $mock->shouldReceive('readStream')->andReturnUsing(fn ($file) => $real->readStream($file));
            $mock->shouldReceive('exists')->andReturnUsing(fn ($file) => $real->exists($file));
        }));

        $group = $this->group();
        $author = $this->memberOf($group);

        // Matched without identifier quotes: sqlite emits `"` and MySQL a backtick, and a
        // grammar-bound match would silently never fire on the other engine.
        DB::listen(function ($query) {
            // The join-row insert is the one step that runs after the bytes have landed.
            if (str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'group_message_images')) {
                throw new RuntimeException('boom');
            }
        });

        try {
            app(CreateGroupMessage::class)($author, $group, 'look', [], [$this->upload()]);
            $this->fail('the write should have thrown');
        } catch (RuntimeException $e) {
            // AssertionFailedError is itself a RuntimeException, so the message is what tells the
            // two apart.
            $this->assertSame('boom', $e->getMessage(), 'the write failed for the wrong reason');
        }

        $this->assertDatabaseCount('group_messages', 0);
        $this->assertDatabaseCount('group_message_images', 0);
        $this->assertDatabaseCount('files', 0);
        $this->assertEmpty(Storage::disk('local')->allFiles(), 'the stored bytes must be compensated off the disk');
    }

    public function test_a_second_file_failing_to_store_takes_the_first_with_it(): void
    {
        config(['openpne.files.disk' => 'local']);
        Storage::fake('local');
        $real = new DiskFileStorage('local');
        $writes = 0;
        $this->instance(FileStorage::class, Mockery::mock(FileStorage::class, function ($mock) use ($real, &$writes) {
            $mock->shouldReceive('writeStream')->andReturnUsing(function ($file, $stream) use ($real, &$writes) {
                if (++$writes === 2) {
                    throw new RuntimeException('boom');
                }

                return $real->writeStream($file, $stream);
            });
            $mock->shouldReceive('delete')->andReturnUsing(fn ($file) => $real->delete($file));
            $mock->shouldReceive('readStream')->andReturnUsing(fn ($file) => $real->readStream($file));
            $mock->shouldReceive('exists')->andReturnUsing(fn ($file) => $real->exists($file));
        }));

        $group = $this->group();
        $author = $this->memberOf($group);

        try {
            app(CreateGroupMessage::class)($author, $group, 'look', [], [$this->upload('a.png'), $this->upload('b.png')]);
            $this->fail('the write should have thrown');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage(), 'the write failed for the wrong reason');
        }

        $this->assertSame(2, $writes);
        $this->assertDatabaseCount('group_messages', 0);
        $this->assertDatabaseCount('group_message_images', 0);
        $this->assertDatabaseCount('files', 0);
        $this->assertEmpty(Storage::disk('local')->allFiles(), 'the first file\'s bytes must be compensated off the disk');
    }

    /** Every slot, not just the first: a purge that stopped at one would strand two files' bytes. */
    public function test_deleting_the_message_purges_every_slots_bytes(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", [
                'body' => 'look',
                'images' => [$this->upload('a.png'), $this->upload('b.png'), $this->upload('c.png')],
            ])
            ->json('id');
        $files = $this->attachedFiles(GroupMessage::findOrFail($id));
        $this->assertCount(3, $files);

        $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk/messages/{$id}/delete")
            ->assertOk()->assertExactJson(['ok' => true]);

        foreach ($files as $file) {
            $this->assertDatabaseMissing('files', ['id' => $file->getKey()]);
            $this->assertFalse(app(FileStorage::class)->exists($file));
        }
    }

    public function test_deleting_the_group_purges_every_slots_talk_bytes(): void
    {
        $group = $this->group();
        $author = $this->adminOf($group);
        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", [
                'body' => 'look',
                'images' => [$this->upload('a.png'), $this->upload('b.png'), $this->upload('c.png')],
            ])
            ->json('id');
        $files = $this->attachedFiles(GroupMessage::findOrFail($id));
        $this->assertCount(3, $files);

        app(DeleteGroup::class)->purge($group);

        $this->assertDatabaseMissing('groups', ['id' => $group->getKey()]);
        foreach ($files as $file) {
            $this->assertDatabaseMissing('files', ['id' => $file->getKey()]);
            $this->assertFalse(app(FileStorage::class)->exists($file));
        }
    }

    public function test_a_failed_purge_leaves_the_bytes_on_the_disk(): void
    {
        config(['openpne.files.disk' => 'local']);
        Storage::fake('local');
        $group = $this->group();
        $id = $this->postThreeImages($group, $this->memberOf($group));
        $files = $this->attachedFiles(GroupMessage::findOrFail($id));
        $this->assertCount(3, $files);

        GroupMessage::deleting(function (): void {
            throw new RuntimeException('the delete failed after the sweep');
        });

        $this->assertPurgeFails(fn () => app(DeleteGroupMessage::class)->purge(GroupMessage::findOrFail($id)), 'the delete failed after the sweep');

        $this->assertDatabaseHas('group_messages', ['id' => $id]);
        $this->assertFilesKept($files);
    }

    public function test_a_storage_failure_while_reclaiming_the_bytes_does_not_bring_the_message_back(): void
    {
        config(['openpne.files.disk' => 'local']);
        Storage::fake('local');
        $group = $this->group();
        $id = $this->postThreeImages($group, $this->memberOf($group));
        $files = $this->attachedFiles(GroupMessage::findOrFail($id));
        $this->assertCount(3, $files);
        $this->storageThatCannotDelete();

        $this->assertPurgeFails(fn () => app(DeleteGroupMessage::class)->purge(GroupMessage::findOrFail($id)), 'the storage is down');

        $this->assertDatabaseMissing('group_messages', ['id' => $id]);
        $this->assertFilesKept($files);
    }

    public function test_a_storage_failure_while_reclaiming_the_talk_bytes_does_not_bring_the_group_back(): void
    {
        config(['openpne.files.disk' => 'local']);
        Storage::fake('local');
        $group = $this->group();
        $id = $this->postThreeImages($group, $this->adminOf($group));
        $files = $this->attachedFiles(GroupMessage::findOrFail($id));
        $this->assertCount(3, $files);
        $this->storageThatCannotDelete();

        $this->assertPurgeFails(fn () => app(DeleteGroup::class)->purge($group), 'the storage is down');

        $this->assertDatabaseMissing('groups', ['id' => $group->getKey()]);
        $this->assertFilesKept($files);
    }

    private function postThreeImages(Group $group, Member $author): int
    {
        return $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", [
                'body' => 'look',
                'images' => [$this->upload('a.png'), $this->upload('b.png'), $this->upload('c.png')],
            ])
            ->assertCreated()
            ->json('id');
    }

    private function storageThatCannotDelete(): void
    {
        $this->instance(FileStorage::class, Mockery::mock(FileStorage::class, function ($mock) {
            $mock->shouldReceive('delete')->andThrow(new RuntimeException('the storage is down'));
        }));
    }

    private function assertPurgeFails(callable $purge, string $message): void
    {
        $thrown = null;
        try {
            $purge();
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertSame($message, $thrown?->getMessage(), 'the purge did not fail the way it was made to');
    }

    /** @param list<File> $files */
    private function assertFilesKept(array $files): void
    {
        foreach ($files as $file) {
            $this->assertDatabaseHas('files', ['id' => $file->getKey()]);
            Storage::disk('local')->assertExists($file->name);
        }
    }

    // --- FilePolicy: a talk image inherits the conversation's read gate ---

    private function talkImage(GroupMessage $message): File
    {
        return File::factory()->create([
            'type' => 'image/png',
            'related_entity_type' => 'groupMessage',
            'related_entity_id' => $message->getKey(),
        ]);
    }

    private function messageIn(Group $group): GroupMessage
    {
        return GroupMessage::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $this->memberOf($group)->getKey(),
        ]);
    }

    public function test_an_everyone_groups_image_is_visible_to_any_member(): void
    {
        $image = $this->talkImage($this->messageIn($this->group(TopicReadAccess::Everyone)));

        $this->assertTrue(Gate::forUser(Member::factory()->create())->allows('view', $image));
    }

    public function test_a_members_only_groups_image_is_hidden_from_a_non_member(): void
    {
        $group = $this->group(TopicReadAccess::MembersOnly);
        $image = $this->talkImage($this->messageIn($group));

        $this->assertFalse(Gate::forUser(Member::factory()->create())->allows('view', $image));
        $this->assertTrue(Gate::forUser($this->memberOf($group))->allows('view', $image));
    }

    public function test_a_guest_never_sees_a_talk_image(): void
    {
        $image = $this->talkImage($this->messageIn($this->group(TopicReadAccess::Everyone)));

        $this->assertFalse(Gate::forUser(null)->allows('view', $image));
    }

    public function test_switching_the_unit_off_takes_the_image_with_it(): void
    {
        $group = $this->group(TopicReadAccess::Everyone);
        $image = $this->talkImage($this->messageIn($group));
        $viewer = $this->memberOf($group);
        $this->assertTrue(Gate::forUser($viewer)->allows('view', $image));

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->freshRequestState();

        $this->assertFalse(Gate::forUser($viewer)->allows('view', $image));
    }

    public function test_the_bytes_are_served_to_a_reader_and_refused_to_an_outsider(): void
    {
        $group = $this->group(TopicReadAccess::MembersOnly);
        $author = $this->memberOf($group);
        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", ['body' => 'look', 'images' => [$this->upload()]])
            ->json('id');
        $url = $this->attachedFile(GroupMessage::findOrFail($id))->url();

        $this->actingAs($author)->get($url)->assertOk();
        $this->actingAs(Member::factory()->create())->get($url)->assertNotFound();
    }

    // --- a picture is a message ---

    /** The body is stored empty, not null. */
    public function test_a_message_can_be_pictures_alone(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", ['images' => [$this->upload()]])
            ->assertCreated()
            ->json('id');

        $this->assertSame('', GroupMessage::findOrFail($id)->body);
        $this->assertDatabaseHas('group_message_images', ['group_message_id' => $id, 'number' => 1]);
    }

    /** TrimStrings then ConvertEmptyStringsToNull, so a bar of spaces reaches the write as the empty body it is. */
    public function test_a_body_of_only_whitespace_is_the_same_as_none(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", ['body' => "   \n  ", 'images' => [$this->upload()]])
            ->assertCreated()
            ->json('id');

        $this->assertSame('', GroupMessage::findOrFail($id)->body);
    }

    /** The other arm of required_without_all: a pre-deploy tab sends `image`, and it excuses the body too. */
    public function test_the_legacy_single_image_wire_also_stands_in_for_a_body(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", ['image' => $this->upload()])
            ->assertCreated()
            ->json('id');

        $this->assertSame('', GroupMessage::findOrFail($id)->body);
        $this->assertDatabaseHas('group_message_images', ['group_message_id' => $id, 'number' => 1]);
    }

    public function test_a_message_with_neither_words_nor_pictures_is_refused(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $this->actingAs($author)
            ->postJson("/groups/{$group->getKey()}/talk", [])
            ->assertJsonValidationErrorFor('body');

        $this->assertDatabaseCount('group_messages', 0);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('bodiesThatAreNotStrings')]
    public function test_a_body_of_the_wrong_type_is_refused(array $payload): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $response = $this->actingAs($author)
            ->postJson("/groups/{$group->getKey()}/talk", $payload)
            ->assertJsonValidationErrorFor('body');

        // The type rule, not "say something": a value of the wrong shape is present, and coercing it
        // to a string would post it as words the member never wrote.
        $this->assertNotSame(__('Enter a message or attach an image.'), $response->json('errors.body.0'));
        $this->assertDatabaseCount('group_messages', 0);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function bodiesThatAreNotStrings(): array
    {
        return [
            'a number' => [['body' => 123]],
            'an array' => [['body' => ['nope']]],
        ];
    }

    public function test_a_forged_mention_on_a_picture_only_message_stores_and_notifies_nothing(): void
    {
        Notification::fake();
        $group = $this->group();
        $author = $this->memberOf($group);
        $target = $this->memberOf($group);

        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", [
                'mentions' => [['member_id' => $target->getKey(), 'offset' => 0, 'length' => 4]],
                'images' => [$this->upload()],
            ])
            ->assertCreated()
            ->json('id');

        $this->assertDatabaseCount('group_message_mentions', 0);
        $this->assertSame('', GroupMessage::findOrFail($id)->body);
        Notification::assertNothingSent();
    }

    // --- validation ---

    public function test_a_refused_file_is_a_422_naming_its_slot(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        // A PDF is a file attachment now; a picture only the sidecar reads is what a GD site refuses.
        $heic = UploadedFile::fake()->createWithContent('IMG_0001.heic', (string) file_get_contents(base_path('tests/Fixtures/images/heic-gps-orientation.heic')));
        $this->actingAs($author)
            ->postJson("/groups/{$group->getKey()}/talk", [
                'body' => 'look',
                'images' => [$this->upload(), $heic],
            ])
            ->assertJsonValidationErrorFor('images.1');

        $this->assertDatabaseCount('group_messages', 0);
        $this->assertDatabaseCount('files', 0);
    }

    /**
     * FormData encodes the textarea's LF newlines as CRLF in transit, so an offset computed over the
     * LF value would be one position short per preceding line break.
     */
    public function test_a_multipart_send_with_newlines_keeps_its_mention_offsets(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $target = Member::factory()->create(['name' => 'Bob']);
        DB::table('group_members')->insert([
            'group_id' => $group->getKey(), 'member_id' => $target->getKey(), 'role' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Offsets are the ones a browser computes over the DOM value, whose newlines are LF.
        $lfBody = "one\ntwo\n@Bob";
        $offset = mb_strpos($lfBody, '@Bob');

        $id = $this->actingAs($author)
            ->withHeader('Accept', 'application/json')->post("/groups/{$group->getKey()}/talk", [
                // What the wire actually carries.
                'body' => str_replace("\n", "\r\n", $lfBody),
                'mentions' => [['member_id' => $target->getKey(), 'offset' => $offset, 'length' => 4]],
                'images' => [$this->upload()],
            ])
            ->assertCreated()
            ->json('id');

        $this->assertSame($lfBody, GroupMessage::findOrFail($id)->body, 'the body is stored with LF');
        $this->assertDatabaseHas('group_message_mentions', [
            'group_message_id' => $id,
            'member_id' => $target->getKey(),
            'offset' => $offset,
        ]);
        $this->assertDatabaseCount('group_message_images', 1);
    }
}
