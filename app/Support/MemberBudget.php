<?php

declare(strict_types=1);

namespace App\Support;

use App\Mcp\Tools\McpTool;
use App\Models\Member;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * What one member may do in a minute, on the screens and through the MCP tools together. The value names the figure under
 * openpne.throttle. The screens spend it by a route's named limiter (AppServiceProvider), a tool by {@see McpTool::overBudget()}.
 */
enum MemberBudget: string
{
    case Posting = 'posting';
    case DirectMessage = 'direct_message';
    case Reaction = 'reaction';
    case Search = 'search';

    /** The name a route's `throttle:` takes. */
    public function limiter(): string
    {
        return match ($this) {
            self::Posting => 'posting',
            self::DirectMessage => 'direct-message-send',
            self::Reaction => 'reaction',
            self::Search => 'search',
        };
    }

    /** What the limiter's keys begin with. */
    public function prefix(): string
    {
        return str_replace('_', '-', $this->value);
    }

    public function perMinute(): int
    {
        return max(0, (int) config('openpne.throttle.'.$this->value));
    }

    public function envName(): string
    {
        return 'OPENPNE_THROTTLE_'.strtoupper($this->value);
    }

    public function default(): int
    {
        return match ($this) {
            self::Posting => ThrottleDefaults::POSTING,
            self::DirectMessage => ThrottleDefaults::DIRECT_MESSAGE,
            self::Reaction => ThrottleDefaults::REACTION,
            self::Search => ThrottleDefaults::SEARCH,
        };
    }

    /** 0 once one is spent, or while the site sets no limit; otherwise the seconds until the minute ends. */
    public function spend(Member $member): int
    {
        return $this->perMinute() === 0 ? 0 : AtomicCounter::spend($this->key($member), $this->perMinute(), 60);
    }

    /** Where {@see ThrottleRequests} counts the named limiter; MemberBudgetTest holds the two together. */
    private function key(Member $member): string
    {
        return md5($this->limiter().$this->prefix().'|'.$member->getKey());
    }
}
