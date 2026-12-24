<?php

declare(strict_types=1);

namespace App\Features\Group;

use App\Support\Stream\StreamCursor;

/**
 * A place among posts of several tables: the time and id of a stream cursor, and the source that tells
 * two posts of the same second and id apart.
 */
final readonly class GroupPhotoCursor
{
    public function __construct(private StreamCursor $at, private GroupPhotoSource $source) {}

    /** The largest id is refused as well, since in() looks one past it. */
    public static function tryParse(mixed $value): ?self
    {
        if (! is_string($value) || ($cut = strrpos($value, '|')) === false) {
            return null;
        }

        $at = StreamCursor::tryParse(substr($value, 0, $cut));
        $source = GroupPhotoSource::tryFrom(substr($value, $cut + 1));

        return $at === null || ! is_int($at->id) || $at->id === PHP_INT_MAX || $source === null ? null : new self($at, $source);
    }

    /** Where the rows of $source go on: a source that sorts later still has its own row of this second and id to show. */
    public function in(GroupPhotoSource $source): StreamCursor
    {
        return strcmp($source->value, $this->source->value) > 0 ? new StreamCursor($this->at->at, $this->at->id + 1) : $this->at;
    }

    public function __toString(): string
    {
        return $this->at.'|'.$this->source->value;
    }
}
