<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Data;

use App\Features\GroupCalendar\EntryColor;
use App\Features\GroupCalendar\Repeat;

/** Days are Y-m-d and times H:i, on the site's clock. No start time is a whole day. */
final readonly class CalendarEntryData
{
    public function __construct(
        public string $title,
        public string $startDate,
        public string $endDate,
        public ?string $startTime = null,
        public ?string $endTime = null,
        public ?string $place = null,
        public ?string $note = null,
        public ?Repeat $repeats = null,
        public ?string $repeatsUntil = null,
        /** Sent by a form that knows nothing of repeats, as one open since before an update: what is there stands. */
        public bool $keepsRepeats = false,
        public ?EntryColor $color = null,
        /** As $keepsRepeats, of a form that knows nothing of colors. */
        public bool $keepsColor = false,
    ) {}

    /** @return array<string, string|Repeat|EntryColor|null> */
    public function columns(): array
    {
        return [
            'title' => $this->title,
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
            'start_time' => $this->startTime,
            'end_time' => $this->endTime,
            'place' => $this->place,
            'note' => $this->note,
            ...($this->keepsRepeats ? [] : ['repeats' => $this->repeats, 'repeats_until' => $this->repeatsUntil]),
            ...($this->keepsColor ? [] : ['color' => $this->color]),
        ];
    }
}
