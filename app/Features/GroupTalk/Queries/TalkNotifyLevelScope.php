<?php

declare(strict_types=1);

namespace App\Features\GroupTalk\Queries;

use App\Features\GroupTalk\TalkNotifyLevel;
use Illuminate\Database\Query\Builder;

/** TalkNotifyLevel::isQuiet() as a condition on group_members, for a caller's own parentheses. */
final class TalkNotifyLevelScope
{
    public static function notQuiet(Builder $query): Builder
    {
        return $query->whereNull('talk_notify_level')->orWhere('talk_notify_level', TalkNotifyLevel::All->value);
    }
}
