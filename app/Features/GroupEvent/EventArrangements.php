<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Models\GroupEvent;
use App\Support\LocalizedDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * When and where an event is held. The free text beside the date counts as part of the date: OpenPNE 3's
 * form takes the time of day there, and members may still write it so.
 */
final readonly class EventArrangements
{
    private function __construct(
        /** Y-m-d */
        public string $openDate,
        public string $openDateComment,
        public string $area,
        /** H:i. Unset, not null, in a job queued by a release without the field: read it through `??`. */
        public ?string $openTime,
    ) {}

    public static function of(GroupEvent $event): self
    {
        return new self(
            $event->open_date->format('Y-m-d'),
            self::collapse((string) $event->open_date_comment),
            self::collapse((string) $event->area),
            $event->open_time,
        );
    }

    /** What differs in $later, or null when nothing does. */
    public function changeTo(self $later): ?EventArrangementChange
    {
        $date = $this->openDate !== $later->openDate
            || ($this->openTime ?? null) !== ($later->openTime ?? null)
            || $this->openDateComment !== $later->openDateComment;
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
        return Str::trim(preg_replace('/\s++/u', ' ', $text) ?? $text);
    }

    public function dateLine(string $locale): string
    {
        return implode(' ', array_filter([
            LocalizedDate::dateIn(CarbonImmutable::parse($this->openDate), $locale),
            $this->openTime ?? '',
            $this->openDateComment,
        ], fn (string $part): bool => $part !== ''));
    }
}
