<?php

declare(strict_types=1);

namespace App\Features\Polls;

use Carbon\CarbonImmutable;

/** A poll as its author wrote it, checked by {@see PollRules}. */
final readonly class PollDraft
{
    public const MAX_QUESTION = 100;

    public const MAX_LABEL = 60;

    public const MIN_OPTIONS = 2;

    public const MAX_OPTIONS = 10;

    /** @param  list<string>  $options */
    public function __construct(
        public string $question,
        public array $options,
        public bool $multiple = false,
        public bool $showsNames = true,
        public ?CarbonImmutable $closesAt = null,
    ) {}
}
