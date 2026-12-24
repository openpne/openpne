<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Auth\AdminEntry;
use App\Features\Auth\AdminEntryController;
use App\Http\Middleware\EnsureAdministrator;
use App\Models\Member;
use App\Support\SameOriginReferer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The panel's FreshAdminEntry for these screens: the list asks before its dialog opens, and the operation asks again as it runs. */
final class FreshProof
{
    /** Null while the proof is recent; otherwise the way to the entry, which comes back to the page this was asked from. */
    public static function missing(Request $request, Member $actor): ?RedirectResponse
    {
        if (AdminEntry::provenRecently($request->session(), $actor)) {
            return null;
        }

        EnsureAdministrator::returnTo($request->session()->previousUrl());

        return redirect()->route('member.admin_entry', [AdminEntryController::AGAIN => 1], 303);
    }

    public function __invoke(Request $request): RedirectResponse
    {
        $actor = $request->user('member');
        assert($actor instanceof Member);

        return self::missing($request, $actor) ?? redirect(SameOriginReferer::or($request, route('admin.next.members')), 303);
    }
}
