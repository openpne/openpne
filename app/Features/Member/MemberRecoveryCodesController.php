<?php

namespace App\Features\Member;

use App\Features\Member\Actions\RegenerateMemberRecoveryCodes;
use App\Features\Member\Serializers\MemberRecoveryCodesSerializer;
use App\Http\Controllers\Controller;
use App\Http\Middleware\NoStore;
use App\Http\Requests\Member\RegenerateMfaRequest;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/** See docs/internals/security.md, "Member two-factor authentication". */
class MemberRecoveryCodesController extends Controller
{
    public function edit(Request $request): InertiaResponse|Response
    {
        $viewer = $this->viewer();
        $page = Inertia::render('member/config/recovery-codes', MemberRecoveryCodesSerializer::state($viewer, $request->session()));

        $codes = RecoveryCodesPage::revealedCodes($viewer, $request->session());
        if ($codes === null) {
            return $page;
        }

        // Page flash, unlike props, is kept out of the browser history, and the session gives it up
        // while this response is built.
        Inertia::flash('recoveryCodes', $codes);
        try {
            $response = $page->toResponse($request);
        } finally {
            // A build that throws has not taken the codes back, and the session would save them.
            Inertia::forgetFlashed('recoveryCodes', $request);
        }
        $response->headers->set('Cache-Control', NoStore::HEADER);

        return $response;
    }

    public function regenerate(RegenerateMfaRequest $request, RegenerateMemberRecoveryCodes $regenerate): RedirectResponse
    {
        $viewer = $this->viewer();

        $fingerprint = $regenerate($viewer, $request->reauthProof(), $request->session());

        SecurityLog::event('mfa.recovery_codes_regenerated', ['guard' => 'member', 'member_id' => $viewer->getKey()]);

        RecoveryCodesPage::reveal($request->session(), $fingerprint);

        return RecoveryCodesPage::redirect($request);
    }
}
