<?php

namespace App\Http\Requests\Auth;

use App\Rules\MailableEmailAddress;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest as FortifySendPasswordResetLinkRequest;

/** Fortify's, taking an address with misplaced dots, which an upgraded member may hold. */
class SendPasswordResetLinkRequest extends FortifySendPasswordResetLinkRequest
{
    public function rules()
    {
        return [Fortify::email() => ['required', new MailableEmailAddress]];
    }
}
