<?php

declare(strict_types=1);

namespace App\Auth\External;

use RuntimeException;

/** The provider no longer stands for an account it signed in: stopped or deleted there, or to sign in there anew. */
final class AccountStopped extends RuntimeException {}
