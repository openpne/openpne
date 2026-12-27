<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\PasswordAuthority;
use App\Auth\PasswordResetLinkUnusable;
use App\Models\Member;
use App\Models\PasswordHelpRequest;

/** An approved request, asked again under the lock: stopped, used or its helper removed since, it sets nothing. */
final readonly class RequestAuthority implements PasswordAuthority
{
    public function __construct(private int $requestId) {}

    public function spend(Member $locked): void
    {
        $request = PasswordHelpRequest::whereKey($this->requestId)->where('member_id', $locked->getKey())->lockForUpdate()->first();
        if ($request === null || $request->state() !== 'ready' || ! ($request->by_operator || ($request->helper_id !== null && PasswordHelp::helps($request->helper_id, $locked)))) {
            throw new PasswordResetLinkUnusable;
        }
        $request->update(['used_at' => now()]);
        PasswordHelpRequest::where('member_id', $locked->getKey())->whereNull('used_at')->whereNull('stopped_at')->update(['stopped_at' => now()]);
    }
}
