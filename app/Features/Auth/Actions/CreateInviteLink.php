<?php

declare(strict_types=1);

namespace App\Features\Auth\Actions;

use App\Models\InviteLink;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Support\Str;

class CreateInviteLink
{
    public function __invoke(Member $maker, int $days, ?int $maxUses, bool $withoutEmail = false, bool $offersHelp = false): InviteLink
    {
        $link = InviteLink::create([
            'member_id' => $maker->getKey(),
            'token' => Str::random(24),
            'max_uses' => $maxUses,
            'without_email' => $withoutEmail,
            'offers_help' => $offersHelp,
            'expires_at' => now()->addDays($days),
            'created_at' => now(),
        ]);

        SecurityLog::event('invite_link.created', ['invite_link_id' => (int) $link->getKey(), 'member_id' => (int) $maker->getKey()]);

        return $link;
    }
}
