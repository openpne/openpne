<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The target of a check that runs the operation is gone or already being deleted; thrown before the
 * proof is verified, so no code is compared and no proof is spent (docs/internals/security.md, "Member re-authentication").
 */
final class ReauthTargetGone extends NotFoundHttpException
{
    public function __construct()
    {
        parent::__construct('This has already been deleted.');
    }
}
