<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Data;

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
    ) {}

    /** @return array<string, string|null> */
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
        ];
    }
}
