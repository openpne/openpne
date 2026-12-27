<?php

declare(strict_types=1);

namespace App\Features\GroupTools;

use RuntimeException;

/** Why a record was not kept; the message is a word the tool gets, not a sentence for a member. */
final class ToolException extends RuntimeException
{
    public static function changed(): self
    {
        return new self('changed');
    }

    public static function gone(): self
    {
        return new self('gone');
    }

    public static function full(): self
    {
        return new self('full');
    }
}
