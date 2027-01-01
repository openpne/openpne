<?php

declare(strict_types=1);

namespace App\Features\Post\Exceptions;

enum PostActionFailure: string
{
    case CannotPost = 'cannot_post';
    case CannotComment = 'cannot_comment';
    case CannotEdit = 'cannot_edit';
    case CannotDelete = 'cannot_delete';
    /** Another edit took the picture's place since the form was validated. */
    case TooManyImages = 'too_many_images';
}
