<?php

declare(strict_types=1);

namespace App\Features\Auth;

use RuntimeException;

/** A member has the account a registration was to be made with, as when its form was sent twice. */
final class ExternalAccountTaken extends RuntimeException {}
