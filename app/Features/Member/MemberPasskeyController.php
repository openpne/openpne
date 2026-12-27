<?php

namespace App\Features\Member;

use App\Auth\AdminEntry;
use App\Auth\Reauth\PasskeyRegistrationBinding;
use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthTargetGone;
use App\Features\Member\Actions\DeleteMemberPasskey;
use App\Features\Member\Actions\RegisterMemberPasskey;
use App\Features\Member\Serializers\MemberPasskeySerializer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\DeletePasskeyRequest;
use App\Http\Requests\Member\PasskeyStoreRequest;
use App\Notifications\Member\PasskeyRegisteredNotification;
use App\Notifications\Member\PasskeyRemovedNotification;
use App\Support\SecurityLog;
use App\Support\SurfaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** See docs/internals/security.md, "Member passkeys". */
class MemberPasskeyController extends Controller
{
    public function edit(Request $request): InertiaResponse|RedirectResponse
    {
        if (RecoveryCodesPage::takeMove($request->session())) {
            return redirect()->route('member.config.recovery-codes.edit')
                ->with('status', __('The passkey has been registered.'));
        }

        return Inertia::render('member/config/passkeys', MemberPasskeySerializer::state($this->viewer(), $request->session()));
    }

    /** The options come from the identity check, whose grant is bound to their challenge (docs/internals/security.md, "Member passkeys"). */
    public function store(PasskeyStoreRequest $request, RegisterMemberPasskey $register): JsonResponse
    {
        $viewer = $this->viewer();
        $options = $request->registrationOptions();

        try {
            [$passkey, $fingerprint, $undo] = $register($viewer, $request->credential(), $options, $request->session(), $request->reauthGrant());
        } catch (ReauthGrantRefused $e) {
            if (ReauthGrants::wasUsed($request->session(), $viewer, ReauthPurpose::PasskeyAdd, PasskeyRegistrationBinding::subject($options), $e->grantId)) {
                return response()->json(['reason' => 'used'], 409);
            }

            throw $request->reauthAgain();
        }

        if ($fingerprint !== null) {
            RecoveryCodesPage::reveal($request->session(), $fingerprint);
        }
        if ($fingerprint !== null || $viewer->recoveryCodes() === []) {
            RecoveryCodesPage::moveAfterRegistration($request->session());
        }

        // Logged before the enqueue, whose failure is reported: the passkey is stored by now.
        SecurityLog::event('passkey.registered', ['guard' => 'member', 'member_id' => $viewer->getKey(), 'passkey_id' => $passkey->getKey()]);
        RecoveryCodesPage::leadToPanel($request->session(), AdminEntry::completeSetup($request->session(), $viewer));
        rescue(fn () => ($viewer->isReachedByMail() ? Notification::route('mail', $undo->email) : $viewer)->notify(new PasskeyRegisteredNotification($undo->rawToken, $viewer->locale ?? app()->getLocale())));

        return response()->json(['id' => $passkey->getKey(), 'name' => $passkey->name]);
    }

    public function destroy(DeletePasskeyRequest $request, DeleteMemberPasskey $delete, int $id): RedirectResponse
    {
        $viewer = $this->viewer();

        $passkey = $delete($viewer, $id, $request->reauthProof(), $request->session());
        if ($passkey === null) {
            throw new ReauthTargetGone;
        }

        SecurityLog::event('passkey.removed', ['guard' => 'member', 'member_id' => $viewer->getKey(), 'passkey_id' => $passkey->getKey()]);
        rescue(fn () => $viewer->notify(new PasskeyRemovedNotification($viewer->locale ?? app()->getLocale())));

        // Codes outlive a removed passkey while another factor remains, and whoever removed it may have read them.
        if ($viewer->holdsSecondFactor() && $viewer->recoveryCodes() !== []) {
            RecoveryCodesPage::noticeAfterRemoval($request->session(), 'remake');
        }

        return $this->passkeyRedirect($request, __('The passkey has been removed.'));
    }

    private function passkeyRedirect(Request $request, ?string $status = null): RedirectResponse
    {
        $redirect = SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC
            ? redirect()->route('member.config', ['category' => MemberConfigCategory::Passkey->value])
            : redirect()->route('member.config.passkeys.edit');

        return $status === null ? $redirect : $redirect->with('status', $status);
    }
}
