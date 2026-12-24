<?php

declare(strict_types=1);

namespace App\Features\Polls\Exceptions;

use RuntimeException;

/** The poll, its post or the option was gone by the time the write held them. */
final class PollRefused extends RuntimeException {}
