<?php

declare(strict_types=1);

namespace App\Features\Home\Data;

use Carbon\CarbonImmutable;

/** One post on the paper of a month: what may be printed of it, whole, since paper has no page behind it to open. */
final readonly class PaperStory
{
    /**
     * @param  string  $title  empty where the author gave none
     * @param  list<string>  $paragraphs
     * @param  list<array{url: string, width: int|null, height: int|null}>  $pictures
     * @param  list<array{name: string, text: string, before: bool}>  $lines  what a message is read with
     */
    public function __construct(
        public string $kind,
        public string $title,
        public array $paragraphs,
        public string $author,
        public string $group,
        public string $place,
        public CarbonImmutable $day,
        public array $pictures,
        public array $lines = [],
    ) {}
}
