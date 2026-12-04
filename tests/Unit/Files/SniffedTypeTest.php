<?php

declare(strict_types=1);

namespace Tests\Unit\Files;

use App\Files\SniffedType;
use Symfony\Component\Mime\MimeTypeGuesserInterface;
use Symfony\Component\Mime\MimeTypes;
use Tests\TestCase;

class SniffedTypeTest extends TestCase
{
    public function test_every_file_but_an_apng_reads_as_symfonys_own_default_answers(): void
    {
        $plain = new MimeTypes;
        $files = [...glob(base_path('tests/Fixtures/images/*')) ?: [], base_path('composer.json'), base_path('artisan')];
        $checked = 0;

        foreach ($files as $path) {
            if (! is_file($path) || str_ends_with($path, 'apng-2frames.png')) {
                continue;
            }

            $this->assertSame($plain->guessMimeType($path), MimeTypes::getDefault()->guessMimeType($path), basename($path));
            $this->assertSame((new \finfo(FILEINFO_MIME_TYPE))->buffer((string) file_get_contents($path)), SniffedType::ofBytes((string) file_get_contents($path)), basename($path));
            $checked++;
        }

        $this->assertGreaterThan(10, $checked);
    }

    public function test_the_guessers_are_tried_in_order_past_an_unsupported_or_silent_one(): void
    {
        $sniffed = new SniffedType([$this->guesser(false, 'image/gif'), $this->guesser(true, null), $this->guesser(true, 'image/apng'), $this->guesser(true, 'image/jpeg')]);

        $this->assertTrue($sniffed->isGuesserSupported());
        $this->assertSame('image/png', $sniffed->guessMimeType(__FILE__));
    }

    public function test_with_no_supported_guesser_it_stands_aside(): void
    {
        $sniffed = new SniffedType([$this->guesser(false, 'image/apng')]);

        $this->assertFalse($sniffed->isGuesserSupported());
        $this->assertNull($sniffed->guessMimeType(__FILE__));
    }

    public function test_raw_names_are_added_only_beside_the_type_they_read_as(): void
    {
        $this->assertSame(['image/jpeg', 'image/png', 'image/apng'], SniffedType::withRawNames(['image/jpeg', 'image/png']));
        $this->assertSame(['image/jpeg', 'image/gif'], SniffedType::withRawNames(['image/jpeg', 'image/gif']));
        $this->assertSame('image/webp', SniffedType::readAs('image/webp'));
    }

    private function guesser(bool $supported, ?string $answer): MimeTypeGuesserInterface
    {
        return new class($supported, $answer) implements MimeTypeGuesserInterface
        {
            public function __construct(private readonly bool $supported, private readonly ?string $answer) {}

            public function isGuesserSupported(): bool
            {
                return $this->supported;
            }

            public function guessMimeType(string $path): ?string
            {
                return $this->answer;
            }
        };
    }
}
