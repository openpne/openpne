<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Files\FileList;
use App\Admin\Files\FileListScreen;
use App\Features\AdminOperations\AdminOperationType;
use App\Files\FileStorage;
use App\Models\AdminOperation;
use App\Models\File;
use App\Models\Member;
use App\Models\SiteReaction;
use App\Models\TimelinePost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class FileListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite()->actingAsAdmin();
    }

    public function test_a_file_is_found_by_either_name_its_id_and_what_uses_it(): void
    {
        $diary = File::factory()->create(['name' => 'aaaaaa', 'original_filename' => 'Picnic.png', 'type' => 'image/png', 'byte_size' => 2048, 'related_entity_type' => 'diary', 'related_entity_id' => 5]);
        $topic = File::factory()->create(['name' => 'bbbbbb', 'original_filename' => null, 'type' => 'application/pdf', 'byte_size' => 10, 'related_entity_type' => 'groupTopic', 'related_entity_id' => 6]);
        $older = File::factory()->create(['name' => 'cccccc', 'original_filename' => 'x', 'type' => '', 'byte_size' => 0, 'related_entity_type' => 'communityTopic', 'related_entity_id' => 7]);
        $public = File::factory()->create(['name' => 'dddddd', 'original_filename' => 'y', 'type' => 'image/gif', 'byte_size' => 1, 'explicit_visibility' => 'public']);
        $left = File::factory()->create(['name' => 'eeeeee', 'original_filename' => 'z', 'type' => 'image/gif', 'byte_size' => 1, 'related_entity_type' => 'gone_package', 'related_entity_id' => 8]);

        foreach ([
            [['q' => 'picnic'], [$diary]],
            [['q' => 'bbbbbb'], [$topic]],
            [['q' => (string) $older->id], [$older]],
            [['owner' => 'diary'], [$diary]],
            [['owner' => 'groupTopic'], [$older, $topic]],
            [['owner' => 'public'], [$public]],
            [['type' => 'image'], [$left, $public, $diary]],
            [['type' => 'other'], [$older, $topic]],
            [['sort' => 'byte_size', 'owner' => 'groupTopic'], [$older, $topic]],
            [['sort' => '-byte_size', 'owner' => 'groupTopic'], [$topic, $older]],
            [['owner' => 'nothing'], [$left, $public, $older, $topic, $diary]],
        ] as [$query, $found]) {
            $this->assertSame(array_map(fn (File $file): int => $file->id, $found), array_column($this->rows($query), 'id'), json_encode($query));
        }

        $rows = array_column($this->rows(), null, 'id');
        $this->assertSame(['Picnic.png', 'Diary #5', '2 KB', null], [$rows[$diary->id]['name'], $rows[$diary->id]['owner'], $rows[$diary->id]['size'], $rows[$diary->id]['publicUrl']]);
        $this->assertSame(['bbbbbb', null], [$rows[$topic->id]['name'], $rows[$topic->id]['picture']]);
        $this->assertSame(['Public', $public->publicUrl()], [$rows[$public->id]['owner'], $rows[$public->id]['publicUrl']]);
        $this->assertSame('gone_package #8', $rows[$left->id]['owner']);
    }

    public function test_the_filter_names_each_kind_once(): void
    {
        $labels = array_column($this->get(FileListScreen::getUrl())->inertiaProps('list.filters.0.options'), 'label');

        $this->assertSame(array_unique($labels), $labels);

        app()->setLocale('ja');
        $japanese = array_column((new FileList)->toProps(new Request)['filters'][0]['options'], 'label');
        $this->assertSame([], preg_grep('/\A[A-Za-z ]+\z/', $japanese));
    }

    public function test_an_uploaded_picture_is_served_to_guests_and_recorded(): void
    {
        $this->upload(UploadedFile::fake()->image('banner.png', 20, 10))->assertRedirect(FileListScreen::getUrl());

        $file = File::sole();
        $this->assertStringContainsString($file->publicUrl(), session('status'));
        $this->assertSame([AdminOperationType::FileUploaded, $file->id], [AdminOperation::sole()->operation, AdminOperation::sole()->subject_id]);
        $this->signOutAdmin();
        $this->get($file->publicUrl())->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_what_is_no_picture_or_too_large_is_refused(): void
    {
        config(['openpne.images.max_upload_dimension' => 100, 'openpne.images.max_upload_kilobytes' => 50]);
        $svg = UploadedFile::fake()->createWithContent('a.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        foreach ([null, 'text', $svg, UploadedFile::fake()->image('wide.png', 101, 10), UploadedFile::fake()->image('heavy.png', 10, 10)->size(51)] as $image) {
            $this->upload($image)->assertSessionHasErrors('image');
        }
        $this->assertDatabaseCount('files', 0);
        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_a_delete_purges_the_bytes_and_returns_to_the_list_as_it_was(): void
    {
        $file = $this->fileWithBytes();
        $from = FileListScreen::getUrl().'?q=x&page=2';

        $this->from($from)->destroy([$file->id])->assertRedirect($from)->assertSessionHas('status');
        $this->assertModelMissing($file);
        $this->assertFalse(app(FileStorage::class)->exists($file));
        $this->assertSame(AdminOperationType::ContentDeleted, AdminOperation::sole()->operation);

        $this->destroy([$file->id])->assertSessionHas('error');
        $this->assertDatabaseCount('admin_operations', 1);
    }

    public function test_files_deleted_together_are_one_record_that_counts_what_went(): void
    {
        $files = File::factory()->count(3)->create();
        $gone = File::factory()->create();
        $gone->delete();
        $kept = File::factory()->create();

        $this->destroy([...$files->modelKeys(), $gone->id])->assertSessionHas('status', '3 files deleted.');
        $this->assertSame([$kept->id], File::pluck('id')->all());
        $operation = AdminOperation::sole();
        $this->assertSame([AdminOperationType::FilesDeleted, ['count' => 3]], [$operation->operation, $operation->details]);
    }

    public function test_one_that_cannot_be_deleted_does_not_keep_the_rest(): void
    {
        [$first, $second, $third] = File::factory()->count(3)->create();
        File::deleting(static fn (File $file) => $file->is($second) ? throw new RuntimeException('disk') : null);

        $this->destroy([$first->id, $second->id, $third->id])->assertSessionHas('error', 'Files deleted: 2. Files that could not be deleted: 1.');
        $this->assertSame([$second->id], File::pluck('id')->all());
        $this->assertSame(['count' => 2], AdminOperation::sole()->details);
    }

    public function test_a_delete_takes_ids_only_and_not_too_many(): void
    {
        File::factory()->create();
        foreach ([[], ['x'], range(1, FileListScreen::MAX_CHOSEN + 1), ['a' => 1]] as $ids) {
            $this->destroy($ids)->assertSessionHasErrors();
        }
        $this->assertDatabaseCount('files', 1);
    }

    public function test_the_picture_of_a_reaction_says_what_goes_with_it_and_takes_away_what_was_given(): void
    {
        $picture = SiteReaction::factory()->picture()->create();
        $post = TimelinePost::factory()->create();
        DB::table('reactions')->insert(['reactable_type' => $post->getMorphClass(), 'reactable_id' => $post->id, 'member_id' => Member::factory()->create()->id, 'emoji' => $picture->token()]);
        $this->assertStringContainsString('reaction', $this->rows(['q' => (string) $picture->file_id])[0]['takes']);

        $this->destroy([$picture->file_id]);

        $this->assertModelMissing($picture);
        $this->assertDatabaseCount('reactions', 0);
    }

    public function test_only_an_administrator_opens_uploads_or_deletes(): void
    {
        $file = File::factory()->create();
        $this->signOutAdmin();
        $this->actingAs(Member::factory()->create(), 'member');

        $this->get(FileListScreen::getUrl())->assertForbidden();
        $this->upload(UploadedFile::fake()->image('a.png'))->assertForbidden();
        $this->destroy([$file->id])->assertForbidden();
        $this->assertModelExists($file);
    }

    public function test_an_openpne3_upload_with_slashes_in_its_name_opens_from_the_list(): void
    {
        $this->fileWithBytes('upload-bytes', ['name' => '/m5/1300000000_abc.png', 'type' => 'image/png']);
        [$row] = $this->rows();

        $this->assertSame('upload-bytes', $this->get($row['picture'])->assertOk()->streamedContent());
        $this->assertStringStartsWith('attachment', $this->get($row['downloadUrl'])->assertOk()->headers->get('Content-Disposition'));
    }

    public function test_admin_can_fetch_file_bytes_regardless_of_owner(): void
    {
        // A private diary's image would be denied to members by FilePolicy; the admin path serves it.
        $file = $this->fileWithBytes('secret-bytes', [
            'type' => 'image/png',
            'related_entity_type' => 'diary',
            'related_entity_id' => 999,
        ]);

        $response = $this->get(route('admin.file.raw', ['file' => $file->getKey()]));

        $response->assertOk();
        $this->assertSame('secret-bytes', $response->streamedContent());
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_guest_cannot_fetch_file_bytes(): void
    {
        $file = $this->fileWithBytes();

        $this->signOutAdmin();

        $this->get(route('admin.file.raw', ['file' => $file->getKey()]))->assertRedirect(route('login'));
    }

    public function test_logged_in_member_cannot_fetch_file_bytes(): void
    {
        $file = $this->fileWithBytes();

        $this->signOutAdmin();
        $this->actingAs(Member::factory()->create(), 'member');

        $this->get(route('admin.file.raw', ['file' => $file->getKey()]))->assertForbidden();
    }

    /**
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function rows(array $query = []): array
    {
        return $this->get(FileListScreen::getUrl().'?'.http_build_query($query))->assertOk()->inertiaProps('list.rows');
    }

    private function upload(mixed $image): TestResponse
    {
        return $this->post(route('admin.files.upload'), ['image' => $image]);
    }

    /** @param  array<int|string, mixed>  $ids */
    private function destroy(array $ids): TestResponse
    {
        return $this->post(route('admin.files.destroy'), ['ids' => $ids]);
    }

    /** Create a File with real stored bytes via the storage seam. */
    private function fileWithBytes(string $content = 'data', array $attributes = []): File
    {
        $file = File::factory()->create($attributes + ['byte_size' => strlen($content)]);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);
        app(FileStorage::class)->writeStream($file, $stream);
        fclose($stream);

        return $file;
    }
}
