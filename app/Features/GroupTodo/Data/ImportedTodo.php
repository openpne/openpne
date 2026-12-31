<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Data;

/** One of several put on a list at once. The day is Y-m-d. */
final readonly class ImportedTodo
{
    public function __construct(
        public string $title,
        public ?string $note = null,
        public ?string $due = null,
        public bool $done = false,
        /** Names from another app are nobody's here, so only a caller that knows the members of the group says this. */
        public ?int $assigneeId = null,
        public bool $starred = false,
    ) {}
}
