<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Auth\AdminEntry;
use App\Models\Member;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Where a member who left an identity check for a provider comes back to (docs/internals/security.md, "Without a password"). */
final class ReauthReturn
{
    /** The check to open again on the page, as flash, which Inertia keeps out of the browser's history. */
    private const string FLASH = 'reauthReturned';

    /** @param  bool  $confirmed  the check goes on; else the page is shown as it is, for the caller to say why */
    public static function redirect(Request $request, Member $viewer, ReauthPurpose $purpose, ?string $subject, bool $confirmed): RedirectResponse
    {
        if ($purpose === ReauthPurpose::AdminEntry) {
            // Left while the entry was open, it is asked for again.
            return redirect()->route('member.admin_entry', AdminEntry::holds($request->session(), $viewer) ? [AdminEntry::AGAIN => '1'] : []);
        }
        if (SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC) {
            return redirect()->route('member.reauth.show', ['purpose' => $purpose->value, 'subject' => $subject]);
        }
        if ($confirmed) {
            Inertia::flash(self::FLASH, ['purpose' => $purpose->value, 'subject' => $subject, 'lead' => $purpose->confirmLead($subject), 'url' => $purpose->operation($subject)['url'] ?? null]);
        }

        return redirect()->to($purpose->modernUrl($subject));
    }
}
