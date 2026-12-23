<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Models\GroupEvent;
use App\Support\LocalizedDate;
use Carbon\CarbonImmutable;

/**
 * When and where an event is held. The time of day has no column of its own: OpenPNE 3's form takes it
 * in the free text beside the date, so that text counts as part of the date.
 */
final readonly class EventArrangements
{
    private function __construct(
        /** Y-m-d */
        public string $openDate,
        public string $openDateComment,
        public string $area,
    ) {}

    public static function of(GroupEvent $event): self
    {
        return new self(
            $event->open_date->format('Y-m-d'),
            self::collapse((string) $event->open_date_comment),
            self::collapse((string) $event->area),
        );
    }

    /** What differs in $later, or null when nothing does. */
    public function changeTo(self $later): ?EventArrangementChange
    {
        $date = $this->openDate !== $later->openDate || $this->openDateComment !== $later->openDateComment;
        $place = $this->area !== $later->area;

        return match (true) {
            $date && $place => EventArrangementChange::DateAndPlace,
            $date => EventArrangementChange::Date,
            $place => EventArrangementChange::Place,
            default => null,
        };
    }

    /**
     * A difference in spacing is no change to where anyone goes. Not Str::squish(), whose pattern runs
     * out of backtracking on the long runs of spaces the form accepts and then answers null.
     */
    private static function collapse(string $text): string
    {
        return trim(preg_replace('/\s++/u', ' ', $text) ?? $text);
    }

    public function dateLine(string $locale): string
    {
        return rtrim(LocalizedDate::dateIn(CarbonImmutable::parse($this->openDate), $locale).' '.$this->openDateComment);
    }
}
