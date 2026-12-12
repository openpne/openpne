<?php

namespace App\Features\Group\Exceptions;

use DomainException;

class GroupActionException extends DomainException
{
    public function __construct(
        public readonly GroupActionFailure $reason,
        public readonly int $retryAfter = 0,
    ) {
        parent::__construct($reason->value);
    }
}
