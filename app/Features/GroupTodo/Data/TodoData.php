<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Data;

/** What the form of one to-do holds. The day is Y-m-d on the site's clock. */
final readonly class TodoData
{
    public function __construct(
        public string $title,
        public ?string $note = null,
        public ?string $due = null,
        public ?int $assigneeId = null,
        /** Another list of the same group to move it to; null leaves it where it is. */
        public ?int $listId = null,
        public bool $starred = false,
    ) {}
}
