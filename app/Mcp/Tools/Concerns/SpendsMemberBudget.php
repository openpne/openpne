<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Models\Member;
use App\Support\AtomicCounter;
use App\Support\SecurityLog;
use Laravel\Mcp\Response;

/**
 * A write that tells others, counted per member rather than per token, so a second token buys no more of them
 * (docs/internals/mcp.md, "Rate limits").
 */
trait SpendsMemberBudget
{
    /** @param  string  $throttle  the web write's figure under openpne.throttle, spent here in a bucket of its own */
    private function overBudget(Member $member, string $throttle, string $bucket, string $what): ?Response
    {
        $perMinute = max(0, (int) config('openpne.throttle.'.$throttle));
        $retryAfter = $perMinute === 0 ? 0 : AtomicCounter::spend($bucket.'|'.$member->getKey(), $perMinute, 60);
        if ($retryAfter <= 0) {
            return null;
        }

        SecurityLog::event('throttle.hit', [
            'route' => request()->route()?->getName(),
            'member_id' => $member->getKey(),
            'tool' => $this->name(),
        ]);

        return Response::error('Too many '.$what.'. Try again in '.$retryAfter.' seconds.');
    }
}
