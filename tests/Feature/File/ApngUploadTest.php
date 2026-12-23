<?php

declare(strict_types=1);

namespace Tests\Feature\File;

use App\Files\FileStorage;
use App\Files\FileUploader;
use App\Files\SniffedType;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\File;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\Mime\MimeTypeGuesserInterface;
use Symfony\Component\Mime\MimeTypes;
use Tests\TestCase;

/** An APNG is taken as the PNG it also is under GD, on every PHP the app runs on. */
class ApngUploadTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = 'tests/Fixtures/images/apng-2frames.png';

    public function test_an_apng_upload_reads_as_png(): void
    {
        $upload = $this->upload();

        $this->assertSame('image/png', $upload->getMimeType());
        $this->assertSame('png', $upload->guessExtension());
        $this->assertSame('image/png', SniffedType::ofBytes($this->bytes()));
    }

    public function test_an_apng_passes_every_picture_rule(): void
    {
        config(['openpne.images.processor' => 'gd']);

        foreach ([
            'images' => [['images' => [$this->upload()]], PostImageRules::rules()],
            'imageRule' => [['image' => $this->upload()], ['image' => ['required', ...PostImageRules::imageRule()]]],
            'single' => [['image' => $this->upload()], ['image' => PostImageRules::single()]],
            'singleUpload' => [['image' => $this->upload()], ['image' => PostImageRules::singleUpload()]],
        ] as $name => [$data, $rules]) {
            $validator = Validator::make($data, $rules);
            $this->assertTrue($validator->passes(), "{$name}: ".$validator->errors()->first());
        }
    }

    public function test_an_apng_is_stored_as_a_picture_from_a_request_or_a_livewire_upload(): void
    {
        config(['openpne.images.processor' => 'gd']);
        Storage::fake('image_cache');
        Storage::fake(FileUploadConfiguration::disk());
        $this->livewireUpload();

        foreach ([$this->upload(), TemporaryUploadedFile::createFromLivewire('sticker.png')] as $upload) {
            $file = app(FileUploader::class)->store($upload);

            $this->assertSame('image/png', $file->type, $upload::class);
            $this->assertSame([4, 4], [$file->width, $file->height], $upload::class);
            $this->assertSame('sticker.png', $file->original_filename, $upload::class);
        }
    }

    public function test_livewire_names_an_uploads_type_past_symfonys_default(): void
    {
        // Pins why Filament's accepted types carry SniffedType::withRawNames(): a Livewire upload asks finfo itself.
        Storage::fake(FileUploadConfiguration::disk());
        $this->livewireUpload();
        $sentinel = new MimeTypes;
        $sentinel->registerGuesser(new class implements MimeTypeGuesserInterface
        {
            public function isGuesserSupported(): bool
            {
                return true;
            }

            public function guessMimeType(string $path): ?string
            {
                return 'application/x-sentinel';
            }
        });
        $previous = MimeTypes::getDefault();
        MimeTypes::setDefault($sentinel);

        try {
            $this->assertSame('application/x-sentinel', $this->upload()->getMimeType());
            $this->assertSame((new \finfo(FILEINFO_MIME_TYPE))->buffer($this->bytes()), TemporaryUploadedFile::createFromLivewire('sticker.png')->getMimeType());
        } finally {
            MimeTypes::setDefault($previous);
        }
        $this->assertContains((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($this->bytes()), SniffedType::withRawNames(['image/png']));
    }

    public function test_a_stored_apng_is_shown_inline_to_an_admin(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
        $file = File::factory()->create(['type' => 'image/png', 'byte_size' => strlen($this->bytes())]);
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $this->bytes());
        rewind($stream);
        app(FileStorage::class)->writeStream($file, $stream);
        fclose($stream);

        $response = $this->get(route('admin.file.raw', ['file' => $file->getKey()]));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/png');
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
    }

    /** The meta file names the upload as Livewire's own does, and leaves out the type so Livewire sniffs it as in production. */
    private function livewireUpload(): void
    {
        $disk = Storage::disk(FileUploadConfiguration::disk());
        $disk->put(FileUploadConfiguration::path('sticker.png', false), $this->bytes());
        $disk->put(FileUploadConfiguration::path('sticker.png.json', false), (string) json_encode(['name' => 'sticker.png']));
    }

    private function upload(): UploadedFile
    {
        return new UploadedFile(base_path(self::FIXTURE), 'sticker.png', null, null, true);
    }

    private function bytes(): string
    {
        return (string) file_get_contents(base_path(self::FIXTURE));
    }
}
