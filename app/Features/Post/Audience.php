<?php

declare(strict_types=1);

namespace App\Features\Post;

/** Whose rule says who reads a post. */
enum Audience
{
    /** The author's choice on the post, blocks included. */
    case Author;
    /** The group's one setting for its board, events and talk. */
    case Group;
    /** The sender and the recipients. */
    case Correspondents;
}
