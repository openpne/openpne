<?php

namespace App\Models;

use App\Files\ImageSpec;
use App\Files\ImageTransform;
use App\Files\VariantUrlSigner;
use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\FileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

// The bytes are deliberately not a relation on this model: they are reached only through the
// App\Files\FileStorage contract, whatever the backend.
#[Fillable(['name', 'type', 'original_filename', 'related_entity_type', 'related_entity_id', 'explicit_visibility', 'byte_size', 'width', 'height', 'animated'])]
class File extends Model
{
    /** @use HasFactory<FileFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    /** The one `explicit_visibility` value that makes a file web-readable regardless of owner. */
    public const VISIBILITY_PUBLIC = 'public';

    protected $table = 'files';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'related_entity_id' => 'integer',
            'byte_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'animated' => 'boolean',
        ];
    }

    /**
     * What a save takes off its owner, in the transaction that does so: the rows and bytes go after the commit, and
     * openpne:prune-ownerless-files finds what a process stopped in between has left.
     */
    public static function disown(?self ...$files): void
    {
        if (($files = array_filter($files)) !== []) {
            self::query()->whereKey(array_map(static fn (self $file): int => (int) $file->getKey(), array_values($files)))
                ->update(['related_entity_type' => null, 'related_entity_id' => null]);
        }
    }

    /**
     * Always an in-app URL, never a disk URL, so every fetch passes the policy.
     */
    public function url(): string
    {
        return route('file.show', ['file' => $this->name]);
    }

    /**
     * Login-free, and valid only for a file marked `explicit_visibility` public.
     */
    public function publicUrl(): string
    {
        return route('file.public', ['file' => $this->name]);
    }

    public function imageFormat(): ?string
    {
        return ImageSpec::formatFor((string) $this->type);
    }

    /**
     * The size must be whitelisted in `openpne.images.allowed_sizes` (and in `animated_sizes` when
     * $animated) to resolve, and $outputFormat is null for the file's own format or `webp`, the one other
     * format a variant may be asked for (docs/internals/images.md, "A variant may be asked for as WebP").
     * On Classic the requested size is the rendered size (docs/internals/images.md, "Classic is not part of this").
     */
    public function thumbnailUrl(int $width, int $height, bool $square = false, bool $animated = false, ?string $outputFormat = null): string
    {
        if ($square && $animated) {
            throw new InvalidArgumentException('An animated variant is a fit box, never a crop.');
        }

        if ($animated && ! in_array("{$width}x{$height}", config('openpne.images.animated_sizes'), true)) {
            throw new InvalidArgumentException("No animated variant is offered at {$width}x{$height}; see openpne.images.animated_sizes.");
        }

        if ($outputFormat !== null && $outputFormat !== 'webp') {
            throw new InvalidArgumentException("A variant is asked for in the file's own format or as webp, not [{$outputFormat}].");
        }

        $format = $outputFormat ?? $this->imageFormat() ?? 'jpg';
        $geometry = "w{$width}_h{$height}".($square ? '_sq' : '').($animated ? '_a' : '');

        $version = ImageTransform::version();
        $signature = app(VariantUrlSigner::class)->sign($this, "{$format}/{$geometry}/{$this->name}", $version);

        return route('image.show', ['format' => $format, 'geometry' => $geometry, 'name' => $this->name, 'ext' => $format, 'v' => $version, 's' => $signature]);
    }
}
