<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Models\Member;
use App\Models\PasswordHelpRequest;

/** What every page tells a member about their password being set through a helper, since no mail can. */
final class PasswordNotice
{
    /** @return array<string, mixed>|null */
    public static function for(Member $member): ?array
    {
        if (! PasswordHelp::serves($member)) {
            return null;
        }
        $request = PasswordHelp::awaitingAnswer($member);
        if ($request !== null) {
            return ['kind' => 'asked', 'id' => $request->id, 'helper' => $request->helper?->name, 'device' => $request->device,
                'askedAt' => $request->created_at->toIso8601String(), 'usableAt' => $request->usable_at?->toIso8601String(), 'usable' => $request->state() === 'ready'];
        }
        $hold = PasswordHelp::hold($member);

        if ($hold === null) {
            // On the first page alone, as it stays until they do something.
            return request()->routeIs('home') && ! PasswordHelp::prepared($member) ? ['kind' => 'unprepared'] : null;
        }

        return ['kind' => 'held', 'helper' => $hold->helper?->name, 'at' => $hold->used_at?->toIso8601String(),
            'until' => $hold->used_at?->addDays(PasswordHelpRequest::HOLD_DAYS)->toIso8601String()];
    }
}
