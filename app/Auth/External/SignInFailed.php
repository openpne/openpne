<?php

declare(strict_types=1);

namespace App\Auth\External;

use RuntimeException;

/** The provider could not be asked, or what it answered does not hold. The message is for the log. */
final class SignInFailed extends RuntimeException {}
