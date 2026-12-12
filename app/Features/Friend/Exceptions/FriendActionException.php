<?php

namespace App\Features\Friend\Exceptions;

use DomainException;

class FriendActionException extends DomainException
{
    public function __construct(
        public readonly FriendActionFailure $reason,
        public readonly int $retryAfter = 0,
    ) {
        parent::__construct($reason->value);
    }
}
