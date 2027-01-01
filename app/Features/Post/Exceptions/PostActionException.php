<?php

declare(strict_types=1);

namespace App\Features\Post\Exceptions;

use DomainException;

class PostActionException extends DomainException
{
    public function __construct(public readonly PostActionFailure $reason)
    {
        parent::__construct($reason->value);
    }
}
