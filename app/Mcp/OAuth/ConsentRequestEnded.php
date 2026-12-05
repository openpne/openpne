<?php

declare(strict_types=1);

namespace App\Mcp\OAuth;

/** Thrown inside the approve transaction so it rolls back the claim. */
final class ConsentRequestEnded extends \RuntimeException {}
