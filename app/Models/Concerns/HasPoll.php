<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Features\Polls\Queries\PollReader;

/** A post a poll may be made in. Each announces itself as it is read, so a page of them asks for their polls in one query. */
trait HasPoll
{
    protected static function bootHasPoll(): void
    {
        static::retrieved(static function (self $post): void {
            app(PollReader::class)->note($post);
        });
    }
}
