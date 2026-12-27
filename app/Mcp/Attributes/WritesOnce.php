<?php

declare(strict_types=1);

namespace App\Mcp\Attributes;

use App\Mcp\WrittenOnce;
use Attribute;

/** Each call of the tool makes something new, so the same call again is told what was written instead ({@see WrittenOnce}). */
#[Attribute(Attribute::TARGET_CLASS)]
final class WritesOnce {}
