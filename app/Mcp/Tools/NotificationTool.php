<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Middleware\SetLocale;
use App\Models\Member;
use App\Notifications\DirectMessage\DirectMessageReceivedNotification;
use Closure;
use Illuminate\Support\Traits\Localizable;

abstract class NotificationTool extends McpTool
{
    use Localizable;

    /**
     * @template T
     *
     * @param  Closure(): T  $answer
     * @return T
     */
    protected function inLanguageOf(Member $member, Closure $answer): mixed
    {
        return $this->withLocale(in_array($member->locale, SetLocale::SUPPORTED_LOCALES, true) ? $member->locale : app()->getLocale(), $answer);
    }

    /**
     * A notification of a direct message quotes it, so a token kept from the messages is not shown the row either.
     *
     * @return list<class-string>
     */
    protected static function leftOut(): array
    {
        return self::tokenReachesMessages() ? [] : [DirectMessageReceivedNotification::class];
    }
}
