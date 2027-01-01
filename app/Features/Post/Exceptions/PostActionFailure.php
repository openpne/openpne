<?php

declare(strict_types=1);

namespace App\Features\Post\Exceptions;

enum PostActionFailure: string
{
    case CannotDelete = 'cannot_delete';
}
