<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use RuntimeException;

final class ReauthGrantRefused extends RuntimeException
{
    public function __construct(public readonly ?string $grantId)
    {
        parent::__construct('The identity check this save carried is not usable.');
    }
}
