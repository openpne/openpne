<?php

declare(strict_types=1);

namespace Tests\Feature\File;

use App\Files\ImageProcessingException;
use App\Files\ImageProcessor;
use App\Files\ImageSpec;

class GdImageProcessorContractTest extends ImageProcessorContractTestCase
{
    protected function processor(): ImageProcessor
    {
        config(['openpne.images.processor' => 'gd']);
        $this->app->forgetInstance(ImageProcessor::class);

        return $this->app->make(ImageProcessor::class);
    }

    protected function appliesOrientation(): bool
    {
        return extension_loaded('exif');
    }

    public function test_a_declared_side_over_the_limit_is_refused_as_such(): void
    {
        // The per-side limit is GD's alone: the shared header test also passes through the pixel cap.
        config(['openpne.images.max_upload_dimension' => 100, 'openpne.images.max_source_pixels' => 1_000_000_000]);

        try {
            $this->processor()->process($this->pngHeaderClaiming(200, 10), 'image/png', ImageSpec::canonical('png'));
            $this->fail('A 200 px side passed a 100 px limit.');
        } catch (ImageProcessingException $e) {
            $this->assertStringContainsString('side limit', $e->getMessage());
        }
    }

    public function test_a_heic_is_not_read_however_it_is_labelled(): void
    {
        // GD has no HEIF decoder: the intake says so, and a row typed by its canonical whose bytes
        // are HEIC (uploaded under the sidecar) is refused at the decode rather than misread.
        $this->assertNull($this->processor()->intake()->canonicalFormat('image/heic'));

        $this->expectException(ImageProcessingException::class);
        $this->processor()->process($this->fixture('heic-gps-orientation.heic'), 'image/jpeg', ImageSpec::canonical('jpg'));
    }

    public function test_a_picture_whose_last_byte_is_an_equals_sign_is_read(): void
    {
        // One lossless WebP in a few thousand ends so by chance; bytes after a JPEG's end are the plain way to make one.
        ob_start();
        imagejpeg(imagecreatetruecolor(8, 6));
        $jpeg = ob_get_clean().'=';

        $this->assertSame(8, $this->processor()->process($jpeg, 'image/jpeg', ImageSpec::canonical('jpg'))->width);
    }

    public function test_an_animated_webp_is_refused_whatever_it_is_labelled(): void
    {
        // Labelled as a stored row may be: the canonical's type under the sidecar, or an OpenPNE 3 row's wrong one.
        foreach (['image/webp', 'image/gif'] as $mime) {
            try {
                $this->processor()->process($this->fixture('webp-animated-3frames.webp'), $mime, ImageSpec::canonical('webp'));
                $this->fail("An animated WebP labelled {$mime} was taken.");
            } catch (ImageProcessingException $e) {
                $this->assertStringContainsString('animated WebP', $e->getMessage());
            }
        }

        $this->assertSame('image/webp', $this->processor()->process($this->fixture('webp-vp8x-meta.webp'), 'image/webp', ImageSpec::canonical('webp'))->mime);
    }

    public function test_an_apngs_canonical_holds_the_pixels_of_the_same_png_without_its_animation_chunks(): void
    {
        // A fully transparent pixel keeps its colour only through the native write, which an APNG reaches only read as a PNG.
        foreach ([$this->rgbaWithTransparency(), $this->paletteWithTransparency()] as $png) {
            $this->assertSame($this->pixelData($this->canonical($png, 'image/png')->bytes), $this->pixelData($this->canonical($this->asApng($png), 'image/png')->bytes));
        }
    }

    public function test_a_body_that_does_not_decode_fails_deterministically(): void
    {
        // A sound header over pixels that are not PNG data: past the preflight, refused by GD (libvips
        // would decode it to something).
        $this->expectException(ImageProcessingException::class);
        $this->expectExceptionMessage('decoded');

        $this->processor()->process($this->pngWithGarbagePixels(10, 10, 64), 'image/png', ImageSpec::canonical('png'));
    }

    private function rgbaWithTransparency(): string
    {
        $gd = imagecreatetruecolor(2, 1);
        imagealphablending($gd, false);
        imagesavealpha($gd, true);
        imagesetpixel($gd, 0, 0, imagecolorallocatealpha($gd, 255, 0, 0, 127));
        imagesetpixel($gd, 1, 0, imagecolorallocatealpha($gd, 0, 255, 0, 64));
        ob_start();
        imagepng($gd);

        return (string) ob_get_clean();
    }

    private function paletteWithTransparency(): string
    {
        $gd = imagecreate(2, 1);
        imagesetpixel($gd, 0, 0, imagecolorallocatealpha($gd, 255, 0, 0, 127));
        imagesetpixel($gd, 1, 0, imagecolorallocate($gd, 0, 255, 0));
        ob_start();
        imagepng($gd);

        return (string) ob_get_clean();
    }

    /** One frame of acTL + fcTL ahead of the first IDAT, which is all libmagic needs to name the bytes image/apng. */
    private function asApng(string $png): string
    {
        [, $width, $height] = unpack('N2', substr($png, 16, 8)) ?: [0, 0, 0];
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $idat = (int) strpos($png, 'IDAT') - 4;

        return substr($png, 0, 33).$chunk('acTL', pack('NN', 1, 0)).substr($png, 33, $idat - 33)
            .$chunk('fcTL', pack('NNNNNnnCC', 0, $width, $height, 0, 0, 1, 1, 0, 0)).substr($png, $idat);
    }

    /** The inflated IDAT, as the deflate stream itself differs between PHP 8.5 and 8.6. */
    private function pixelData(string $png): string
    {
        $data = '';
        for ($at = 8; $at < strlen($png); $at += 12 + $length) {
            $length = unpack('N', substr($png, $at, 4))[1];
            if (substr($png, $at + 4, 4) === 'IDAT') {
                $data .= substr($png, $at + 8, $length);
            }
        }

        return (string) gzuncompress($data);
    }
}
