<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A class of its own, as the status alone is also other conflicts'. The message is what a script that sent the
 * request shows, and what the error pages say.
 */
final class PageOfAnotherMember extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct(__('This page was opened for another account than the one signed in now. Go back to it, reload it and try again.'));
    }
}
