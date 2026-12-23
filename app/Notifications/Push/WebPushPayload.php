<?php

declare(strict_types=1);

namespace App\Notifications\Push;

use Illuminate\Support\Arr;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * The package's toArray() is a bare array_filter, which drops a body of "0" — a message a member
 * did write — along with the unset fields.
 */
final class WebPushPayload extends WebPushMessage
{
    /**
     * What the push library pads a payload up to. One past it goes out unpadded, with a header an
     * `aesgcm` subscription cannot read, and one past 4078 is refused for every device at once.
     */
    private const MAX_BYTES = 2820;

    public function isWithinLimit(): bool
    {
        return $this->bytesOver() <= 0;
    }

    private function bytesOver(): int
    {
        return strlen((string) json_encode($this->toArray())) - self::MAX_BYTES;
    }

    /** Set after every other field: the body is cut to the room they leave, since the title names who and where. */
    public function bodyWithinLimit(string $body): static
    {
        $this->body($body);
        while ($body !== '' && ($over = $this->bytesOver()) > 0) {
            // JSON escapes a character to twelve bytes at most, so this never cuts past what is needed.
            $body = mb_substr($body, 0, -(int) ceil($over / 12));
            $this->body($body);
        }

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return Arr::except(
            array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== [] && $value !== false),
            ['options'],
        );
    }
}
