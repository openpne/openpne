<?php

namespace App\Features\DirectMessage;

use App\Models\DirectMessage;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * A position in a conversation: the (created_at, id) tuple that orders it, as one opaque
 * `{iso8601}|{id}` string. The client only ever echoes a cursor the server handed it, so the tuple
 * encoding stays on this side and a boundary keeps working after the message it was taken from is
 * gone — a cursor names a position, not a row.
 */
final readonly class ConversationCursor
{
    public function __construct(public CarbonImmutable $at, public int $id) {}

    public static function of(DirectMessage $message): self
    {
        return new self(CarbonImmutable::instance($message->created_at), (int) $message->getKey());
    }

    /** Parse a cursor the client echoed back, or null when it is absent or malformed — an array query (`?before[]=`) included. */
    public static function tryParse(mixed $value): ?self
    {
        if (! is_string($value) || ! str_contains($value, '|')) {
            return null;
        }

        [$at, $id] = explode('|', $value, 2);
        if (! ctype_digit($id)) {
            return null;
        }

        try {
            // On the site's clock as the times of rows are, so the same position is written one way.
            return new self(CarbonImmutable::parse($at)->setTimezone(date_default_timezone_get()), (int) $id);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Narrows to the messages at or before this position.
     *
     * @param  Builder<DirectMessage>  $message
     */
    public function upTo(Builder $message): void
    {
        $message->where(fn (Builder $upTo) => $upTo
            ->where('created_at', '<', $this->at)
            ->orWhere(fn (Builder $tie) => $tie
                ->where('created_at', '=', $this->at)
                ->where('id', '<=', $this->id)));
    }

    public function __toString(): string
    {
        return $this->at->format(DateTimeInterface::ATOM).'|'.$this->id;
    }
}
