<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use RuntimeException;

/** The page that started the check drew a state that has since changed; nothing was verified or written. */
final class ReauthStale extends RuntimeException {}
