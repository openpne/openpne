<?php

namespace App\Http\Middleware;

use App\Features\Auth\RegistrationMode;
use App\Models\Member;
use App\Support\SiteMail;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates the member invitation entry: 404 unless the registration mode allows member invites
 * (open/invite), matching OpenPNE 3, which served member/invite only when invite_mode permitted it.
 */
class EnsureMemberInviteAllowed
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = RegistrationMode::current();
        $viewer = $request->user('member');
        // A guest opens somebody's link, whose maker the controller then judges.
        abort_unless($viewer instanceof Member
            ? $mode->allowsInviteLinkOf($viewer)
            : $mode->allowsMemberInvite() || ($mode === RegistrationMode::AdminOnly && ! SiteMail::enabled()), 404);

        return $next($request);
    }
}
