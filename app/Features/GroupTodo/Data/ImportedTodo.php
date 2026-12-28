<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Data;

/** One line brought from another app. The day is Y-m-d. */
final readonly class ImportedTodo
{
    public function __construct(
        public string $title,
        public ?string $note = null,
        public ?string $due = null,
        public bool $done = false,
    ) {}
}
