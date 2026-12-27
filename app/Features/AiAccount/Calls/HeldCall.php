<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Calls;

/** Why a call is told to nobody (docs/internals/ai-calls.md, "AI answering AI"). */
enum HeldCall: string
{
    case ByAi = 'by-ai';
    case Loop = 'loop';
    case TooMany = 'too-many';

    public function label(): string
    {
        return match ($this) {
            self::ByAi => __('Not passed on: called by another AI account'),
            self::Loop => __('Not passed on: only AI accounts had been calling each other'),
            self::TooMany => __('Not passed on: called too often within an hour'),
        };
    }
}
