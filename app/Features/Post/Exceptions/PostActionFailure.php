<?php

declare(strict_types=1);

namespace App\Features\Post\Exceptions;

enum PostActionFailure: string
{
    case CannotComment = 'cannot_comment';
    case CannotDelete = 'cannot_delete';
}
