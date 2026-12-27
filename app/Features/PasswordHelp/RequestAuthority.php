<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\MemberSessions;
use App\Auth\PasswordAuthority;
use App\Auth\PasswordResetLinkUnusable;
use App\Models\Member;
use App\Models\PasswordHelpRequest;

/** An approved request, asked for again under the lock: stopped, used, its helper gone or a device signed in since, it sets nothing. */
final readonly class RequestAuthority implements PasswordAuthority
{
    public function __construct(private int $requestId) {}

    public function spend(Member $locked): void
    {
        $request = PasswordHelpRequest::whereKey($this->requestId)->where('member_id', $locked->getKey())->lockForUpdate()->first();
        if ($request === null || $request->state() !== 'ready' || $request->helper_id === null || ! PasswordHelpers::helps($request->helper_id, $locked)
            || ($request->skippedWait() && MemberSessions::of($locked) !== [])) {
            throw new PasswordResetLinkUnusable;
        }
        $request->update(['used_at' => now()]);
    }
}
