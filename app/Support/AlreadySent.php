<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/** Of the same form sent twice at once, the other one was written. Never leaves {@see SentOnce}. */
final class AlreadySent extends RuntimeException
{
    public function __construct(public readonly int $madeId)
    {
        parent::__construct('The same form was written already.');
    }
}
