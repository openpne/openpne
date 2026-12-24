<?php

namespace Tests\Feature\UploadFile;

use App\Files\FileStorage;
use App\Files\ImageIntake;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessor;
use App\Files\ImageSpec;
use App\Files\ProcessedImage;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Diary;
use App\Models\File;
use App\Models\Member;
use App\Models\MemberImage;
use App\Rules\PostUpload;
use App\Services\SnsSettingService;
use App\Support\Feature;
use App\Support\LocalizedDate;
use App\Support\SnsSettingKey;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\Support\ImageBytes;
use Tests\Support\MemoryFileStorage;
use Tests\TestCase;

class UploadFileBoxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('image_cache');
    }

    public function test_the_unit_is_off_until_switched_on(): void
    {
        $member = Member::factory()->create();

        $this->assertFalse(Feature::UploadFile->enabled());
        $this->actingAs($member)->get('/files')->assertNotFound();
        $this->actingAs($member)->post('/files', ['file' => UploadedFile::fake()->create('a.pdf', 1)])->assertNotFound();
        $this->actingAs($member)->get('/')->assertOk()->assertDontSee('globalNav_uploadFile', false);

        $this->switchOn();
        $this->actingAs($member)->get('/')->assertOk()->assertSee('id="globalNav_uploadFile"', false);
    }

    public function test_a_skinned_header_carries_the_folder_only_while_on(): void
    {
        $this->setSnsSetting(SnsSettingKey::ClassicTheme, 'cerulean');
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/')->assertOk()->assertDontSee('id="file-menu"', false);

        $this->switchOn();
        $html = (string) $this->actingAs($member)->get('/')->getContent();
        $this->assertMatchesRegularExpression('#<ul class="nav pull-right" id="file-menu">\s*<li><a href="'.preg_quote(route('upload_file.index'), '#').'"#', $html);
    }

    public function test_only_a_stored_one_switches_it_on(): void
    {
        foreach (['0' => false, '' => false, 'yes' => false, 'true' => false, '1' => true] as $value => $on) {
            DB::table('sns_settings')->updateOrInsert(['key' => 'feature_upload_file_enabled'], ['value' => (string) $value]);
            app(SnsSettingService::class)->clearCache();
            $this->assertSame($on, Feature::UploadFile->enabled(), "stored '{$value}'");
        }
    }

    public function test_a_guest_is_sent_to_login(): void
    {
        $this->switchOn();

        $this->get('/files')->assertRedirect(route('login'));
    }

    public function test_an_upload_lands_in_the_box_and_answers_at_its_unguessable_url(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();

        $response = $this->actingAs($owner)->post('/files', ['file' => UploadedFile::fake()->createWithContent('報告 書.pdf', '%PDF-1.4 box')]);

        $file = File::query()->sole();
        $response->assertRedirect(route('upload_file.index'))->assertSessionHas('uploaded', $file->id);
        $this->assertSame(['member', $owner->id], [$file->related_entity_type, (int) $file->related_entity_id]);
        $this->assertDatabaseHas('member_uploads', ['file_id' => $file->id]);

        $page = $this->actingAs($owner)->get('/files');
        $page->assertOk()->assertSee('id="page_f_list"', false)->assertSee('報告 書.pdf');
        $url = url("/f/{$file->name}.pdf");
        $page->assertSee($url, false)->assertSee(LocalizedDate::dateTime($file->created_at));

        $download = $this->actingAs(Member::factory()->create())->get($url);
        $download->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $download->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
        $this->assertSame('%PDF-1.4 box', $download->streamedContent());

        // The id form would let a walk over ids reach it.
        $this->actingAs(Member::factory()->create())->get("/f/show/{$file->id}.pdf")->assertNotFound();
    }

    public function test_the_url_carries_the_extension_or_none_and_ignores_what_is_sent(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();

        foreach (['資料.日本語' => '.日本語', 'README' => '', 'a.b?c' => '', 'x.tar.gz' => '.gz', 'shell.php' => '', 'old.PHP5' => '', 'x.phtml' => ''] as $name => $suffix) {
            $this->actingAs($owner)->post('/files', ['file' => UploadedFile::fake()->createWithContent($name, 'bytes')])->assertRedirect();
            $file = File::query()->latest('id')->first();

            $row = collect($this->listed($owner))->firstWhere('id', $file->id);
            $this->assertSame(url('/f/'.$file->name).$this->encodedSuffix($suffix), $row['url'], $name);
            $this->actingAs($viewer)->get($row['url'])->assertOk();
        }

        $file = File::query()->latest('id')->first();
        $this->actingAs($viewer)->get("/f/{$file->name}.anything")->assertOk();
        $this->actingAs($viewer)->get("/f/{$file->name}.a/b")->assertNotFound();
    }

    public function test_a_sign_in_that_lands_on_a_file_gets_a_page_that_starts_the_download(): void
    {
        $this->switchOn();
        $file = $this->boxUpload(Member::factory()->create());

        $this->actingAs(Member::factory()->create())
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->get("/f/{$file->name}.pdf")
            ->assertOk()->assertJsonPath('component', 'auth/download')->assertJsonPath('props.url', url("/f/{$file->name}.pdf"));
    }

    public function test_a_picture_answers_inline_from_its_canonical(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();

        $this->actingAs($owner)->post('/files', ['file' => UploadedFile::fake()->createWithContent('photo.png', ImageBytes::png(16, 8))])->assertRedirect();
        $file = File::query()->sole();

        $response = $this->actingAs(Member::factory()->create())->get("/f/{$file->name}.png");
        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_the_owners_block_hides_it_and_a_guest_is_sent_to_login(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();
        $blocked = Member::factory()->create();
        $owner->blocksMade()->attach($blocked, ['created_at' => now()]);
        $file = $this->boxUpload($owner);

        $this->actingAs($blocked)->get("/f/{$file->name}.pdf")->assertNotFound();
        $this->freshRequestState();
        $this->get("/f/{$file->name}.pdf")->assertRedirect(route('login'));
        $this->assertSame(url("/f/{$file->name}.pdf"), session('url.intended'));
    }

    public function test_only_an_upload_answers_at_the_name_form(): void
    {
        $this->switchOn();
        $diary = Diary::factory()->create();
        $attachment = $this->stored(str_repeat('a', 40), 'diary', (int) $diary->getKey());
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)->get('/f/'.str_repeat('a', 40).'.pdf')->assertNotFound();
        $this->actingAs($viewer)->get('/f/'.str_repeat('b', 39).'.pdf')->assertNotFound();
        // The attachment keeps its own id form.
        $this->actingAs(Member::query()->findOrFail($diary->member_id))->get("/f/show/{$attachment->id}.pdf")->assertOk();
    }

    public function test_links_keep_working_while_the_unit_is_off(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();
        $upload = $this->boxUpload($owner);
        $legacy = $this->stored("/m{$owner->id}/1699000000old.pdf", 'member', $owner->id, 'old.pdf');

        $this->setSnsSetting(Feature::UploadFile->settingKey(), false);
        $this->freshRequestState();
        $viewer = Member::factory()->create();

        $this->actingAs($owner)->get('/files')->assertNotFound();
        $this->actingAs($viewer)->get("/f/{$upload->name}.pdf")->assertOk();
        $this->actingAs($viewer)->get("/f/show/{$legacy->id}.pdf")->assertOk();
    }

    public function test_the_box_holds_the_members_uploads_and_their_openpne3_files_only(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();
        $id = $owner->id;
        $other = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $id]);

        $upload = $this->boxUpload($owner);
        $legacy = $this->stored("/m{$id}/1699000000old.pdf", 'member', $id, 'old.pdf');
        $hidden = [
            'another member\'s' => $this->boxUpload($other),
            'another member\'s legacy' => $this->stored("/m{$other->id}/1699000000x.pdf", 'member', $other->id),
            'a post attachment' => $this->stored(str_repeat('c', 40), 'diary', (int) $diary->getKey()),
            'owner mismatch' => $this->stored("/m{$id}/1699000000post.pdf", 'diary', (int) $diary->getKey()),
            'upper-case prefix' => $this->stored("/M{$id}/1699000000upper.pdf", 'member', $id),
            'other separator' => $this->stored("/m{$id}x/1699000000sep.pdf", 'member', $id),
            'longer id' => $this->stored("/m{$id}0/1699000000long.pdf", 'member', $id),
            'avatar' => $this->stored("/m{$id}/1699000000face.png", 'member', $id),
            'new avatar' => $this->stored(str_repeat('d', 40), 'member', $id),
        ];
        MemberImage::query()->create(['member_id' => $id, 'file_id' => $hidden['avatar']->id]);

        $listed = array_column($this->listed($owner), 'url', 'id');

        $this->assertEqualsCanonicalizing([$upload->id, $legacy->id], array_keys($listed));
        $this->assertSame(url("/f/show/{$legacy->id}.pdf"), $listed[$legacy->id]);
        $this->actingAs(Member::factory()->create())->get($listed[$legacy->id])->assertOk();

        foreach ($hidden as $label => $file) {
            $this->actingAs($owner)->delete("/files/{$file->id}")->assertNotFound();
            $this->assertModelExists($file);
        }
    }

    public function test_the_box_holds_the_openpne3_profile_photos_that_are_not_the_avatar(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();
        $id = $owner->id;
        $other = Member::factory()->create();

        $avatar = $this->stored("m_{$id}_aaa_jpg", 'member', $id, 'face.jpg');
        MemberImage::query()->create(['member_id' => $id, 'file_id' => $avatar->id]);
        $second = $this->stored("m_{$id}_bbb_jpg", 'member', $id, 'trip.jpg');
        $unnamed = $this->stored("m_{$id}_ccc_jpg", 'member', $id, '');
        $hidden = [
            'the avatar' => $avatar,
            'another member\'s' => $this->stored("m_{$other->id}_ddd_jpg", 'member', $other->id),
            'longer id' => $this->stored("m_{$id}0_eee_jpg", 'member', $id),
            'any character for the underscore' => $this->stored("mx{$id}xfff_jpg", 'member', $id),
            'owner mismatch' => $this->stored("m_{$id}_ggg_jpg", 'member', $other->id),
        ];

        $listed = collect($this->listed($owner))->keyBy('id');
        $this->assertEqualsCanonicalizing([$second->id, $unnamed->id], $listed->keys()->all());
        $this->assertSame(['trip.jpg', url("/f/show/{$second->id}.jpg")], [$listed[$second->id]['name'], $listed[$second->id]['url']]);
        $this->assertSame($unnamed->name, $listed[$unnamed->id]['name']);

        foreach ($hidden as $label => $file) {
            $this->actingAs($owner)->delete("/files/{$file->id}")->assertNotFound();
            $this->assertModelExists($file);
        }

        $this->actingAs($owner)->delete("/files/{$second->id}")->assertRedirect(route('upload_file.index'));
        $this->assertModelMissing($second);
        $this->assertFalse(app(FileStorage::class)->exists($second));
    }

    public function test_a_site_upgraded_with_no_openpne3_tables_left_lists_and_deletes_the_old_files(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();
        $legacy = $this->stored("/m{$owner->id}/1699000000old.pdf", 'member', $owner->id, 'old.pdf');
        $this->assertFalse(Schema::hasTable('member_image'));

        $this->assertSame([$legacy->id], array_column($this->listed($owner), 'id'));
        $this->actingAs($owner)->delete("/files/{$legacy->id}")->assertRedirect(route('upload_file.index'));

        $this->assertModelMissing($legacy);
        $this->assertFalse(app(FileStorage::class)->exists($legacy));
    }

    public function test_deleting_removes_the_row_the_bytes_and_the_link(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();
        $file = $this->boxUpload($owner);

        $this->actingAs($owner)->delete("/files/{$file->id}")->assertRedirect(route('upload_file.index'))->assertSessionHas('status');

        $this->assertModelMissing($file);
        $this->assertDatabaseMissing('member_uploads', ['file_id' => $file->id]);
        $this->assertFalse(app(FileStorage::class)->exists($file));
        $this->actingAs(Member::factory()->create())->get("/f/{$file->name}.pdf")->assertNotFound();
    }

    public function test_withdrawal_and_a_row_delete_take_the_files(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();
        $file = $this->boxUpload($owner);
        $other = $this->boxUpload(Member::factory()->create());

        $other->delete();
        $this->assertDatabaseMissing('member_uploads', ['file_id' => $other->id]);

        $owner->delete();
        $this->assertModelMissing($file);
        $this->assertFalse(app(FileStorage::class)->exists($file));
    }

    public function test_a_failure_after_the_store_leaves_no_row_and_no_bytes(): void
    {
        $this->switchOn();
        $owner = Member::factory()->create();
        DB::beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'insert into "member_uploads"') || str_starts_with($query, 'insert into `member_uploads`')) {
                throw new RuntimeException('marker insert failed');
            }
        });

        foreach (['blob' => null, 'outside the database' => new MemoryFileStorage] as $backend => $store) {
            if ($store !== null) {
                $this->instance(FileStorage::class, $store);
            }

            $this->actingAs($owner)->post('/files', ['file' => UploadedFile::fake()->createWithContent('photo.png', ImageBytes::png(16, 8))])->assertServerError();

            $this->assertSame(0, File::query()->count(), $backend);
            $this->assertSame(0, DB::table('file_bin')->count(), $backend);
            $this->assertSame([], $store?->names() ?? [], $backend);
            $this->assertSame([], Storage::disk('image_cache')->allFiles(), $backend);
        }
    }

    public function test_an_upload_racing_a_finished_withdrawal_stores_nothing(): void
    {
        $this->switchOn();
        $member = Member::factory()->create();
        $withdrawn = false;
        Event::listen(TransactionBeginning::class, function () use ($member, &$withdrawn): void {
            if (! $withdrawn) {
                $withdrawn = true;
                DB::table('members')->where('id', $member->id)->delete();
            }
        });

        $this->actingAs($member)->post('/files', ['file' => UploadedFile::fake()->create('notes.pdf', 3)])->assertNotFound();

        $this->assertTrue($withdrawn);
        $this->assertSame(0, File::query()->count());
    }

    public function test_a_refused_picture_is_an_error_on_each_forms_own_field(): void
    {
        $this->switchOn();
        $this->app->instance(ImageProcessor::class, $this->refusingProcessor());
        $member = Member::factory()->create();
        $picture = fn () => UploadedFile::fake()->createWithContent('photo.png', ImageBytes::png(16, 8));

        $this->actingAs($member)->from('/files')->post('/files', ['file' => $picture()])->assertSessionHasErrors('file');
        $this->actingAs($member)->from('/member/avatar')->post('/member/avatar', ['image' => $picture()])->assertSessionHasErrors('image');
        $this->assertSame(0, File::query()->count());
    }

    public function test_the_field_is_named_as_a_file_while_a_post_still_says_attachment(): void
    {
        $big = UploadedFile::fake()->create('big.zip', 99_999);

        $box = Validator::make(['file' => $big], ['file' => [new PostUpload(__('File'))]]);
        $post = Validator::make(['image' => $big], ['image' => [new PostUpload]]);

        $this->assertStringStartsWith(__('File'), $box->errors()->first('file'));
        $this->assertStringStartsWith(__('Attachment'), $post->errors()->first('image'));
    }

    public function test_modern_renders_the_page_and_offers_the_section_only_when_on(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create();

        $this->actingAs($owner)->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('enabledFeatures.uploadFile', false));

        $this->switchOn();
        $file = $this->boxUpload($owner);

        $this->actingAs($owner)->get('/files')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('upload-file/index')
                ->where('enabledFeatures.uploadFile', true)
                ->where('files.meta.total', 1)
                ->where('files.data.0.id', $file->id)
                ->where('files.data.0.url', url("/f/{$file->name}.pdf"))
            );
    }

    private function switchOn(): void
    {
        $this->setSnsSetting(Feature::UploadFile->settingKey(), true);
        $this->freshRequestState();
    }

    /** @return list<array{id: int, url: string}> */
    private function listed(Member $owner): array
    {
        $mode = config('openpne.surface_mode');
        config(['openpne.surface_mode' => 'modern_default']);
        $props = $this->actingAs($owner)->get('/files')->assertOk()->viewData('page')['props']['files']['data'];
        config(['openpne.surface_mode' => $mode]);

        return $props;
    }

    private function encodedSuffix(string $suffix): string
    {
        return $suffix === '' ? '' : '.'.rawurlencode(substr($suffix, 1));
    }

    private function boxUpload(Member $owner): File
    {
        $before = (int) File::query()->max('id');
        $this->actingAs($owner)->post('/files', ['file' => UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 box')])->assertRedirect();
        $this->app['auth']->forgetGuards();

        return File::query()->where('id', '>', $before)->sole();
    }

    private function stored(string $name, string $ownerType, int $ownerId, string $original = 'x.pdf'): File
    {
        $file = File::factory()->create([
            'name' => $name,
            'original_filename' => $original,
            'type' => 'application/pdf',
            'related_entity_type' => $ownerType,
            'related_entity_id' => $ownerId,
            'byte_size' => 5,
        ]);
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, '%PDF-');
        rewind($stream);
        app(FileStorage::class)->writeStream($file, $stream);
        fclose($stream);

        return $file;
    }

    private function refusingProcessor(): ImageProcessor
    {
        $real = app(ImageProcessor::class);

        return new class($real) implements ImageProcessor
        {
            public function __construct(private readonly ImageProcessor $real) {}

            public function process(string $bytes, string $mime, ImageSpec $spec): ProcessedImage
            {
                throw new ImageProcessingException('refused for the test');
            }

            public function intake(): ImageIntake
            {
                return $this->real->intake();
            }

            public function preservesAnimation(): bool
            {
                return false;
            }
        };
    }
}
