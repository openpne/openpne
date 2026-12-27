<?php

declare(strict_types=1);

namespace App\Features\Search;

use App\Features\Diary\DiarySearch;
use App\Features\GroupTalk\Queries\SearchGroupMessages;
use App\Support\Feature;

/** What the search screen looks through, one at a time, in the order of its tabs. */
enum SearchKind: string
{
    case Diary = 'diary';

    case Timeline = 'timeline';

    case Topic = 'topic';

    case Event = 'event';

    /** The entries of the calendars of every group the reader has joined. */
    case Calendar = 'calendar';

    case Group = 'group';

    /** The talk of every group the reader has joined. */
    case Talk = 'talk';

    /** The reader's own direct messages. */
    case Message = 'message';

    public function available(): bool
    {
        return match ($this) {
            self::Diary => Feature::Diary->enabled() && DiarySearch::enabled(),
            self::Timeline => Feature::Timeline->enabled(),
            self::Topic => Feature::GroupTopic->enabled(),
            self::Event => Feature::GroupEvent->enabled(),
            self::Calendar => Feature::GroupCalendar->enabled(),
            self::Group => Feature::Group->enabled(),
            self::Talk => Feature::GroupTalk->enabled(),
            self::Message => Feature::DirectMessage->enabled(),
        };
    }

    /** @return list<string> */
    public static function availableValues(): array
    {
        return array_column(self::offered(), 'value');
    }

    /** @return list<self> */
    private static function offered(): array
    {
        return array_values(array_filter(self::cases(), fn (self $kind): bool => $kind->available()));
    }

    /**
     * Where to look when one, or the members, hold nothing: talk first, as most of what a small site says is said there.
     *
     * @return list<self>
     */
    public static function besides(?self $searched): array
    {
        $others = array_filter(self::offered(), fn (self $kind): bool => $kind !== $searched);
        usort($others, fn (self $a, self $b): int => ($b === self::Talk) <=> ($a === self::Talk));

        return $others;
    }

    /**
     * How many rows one request reads, found or not; for messages, of each side. A post is capped at 140
     * characters, a talk message is short and the other bodies are neither, so the numbers differ to
     * keep the time alike (docs/internals/search.md).
     */
    public function window(): int
    {
        return match ($this) {
            self::Timeline => 100_000,
            self::Talk => SearchGroupMessages::WINDOW,
            default => 20_000,
        };
    }
}
