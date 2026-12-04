<?php

namespace App\Features\Member;

use App\Auth\Reauth\ReauthTargetGone;
use App\Features\Member\Actions\DeleteMemberPasskey;
use App\Features\Member\Actions\RegisterMemberPasskey;
use App\Features\Member\Serializers\MemberPasskeySerializer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\DeletePasskeyRequest;
use App\Http\Requests\Member\PasskeyReauthRequest;
use App\Http\Requests\Member\PasskeyStoreRequest;
use App\Notifications\Member\PasskeyRegisteredNotification;
use App\Notifications\Member\PasskeyRemovedNotification;
use App\Support\SecurityLog;
use App\Support\SurfaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Support\WebAuthn;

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

    /** The request itself verified the proof and opened the registration window. */
    public function reauth(PasskeyReauthRequest $request): RedirectResponse
    {
        return $this->passkeyRedirect($request);
    }

    public function options(Request $request, GenerateRegistrationOptions $generate): JsonResponse
    {
        abort_unless(PasskeyReauth::isFresh($request->session()), 403, __('Some time has passed since you confirmed your password. Please confirm it again.'));

        $options = $generate($this->viewer());

        // The same session key the vendor request reads back (PasskeyRegistrationRequest::registrationOptions).
        $request->session()->put('passkey.registration_options', WebAuthn::toJson($options));

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function store(PasskeyStoreRequest $request, RegisterMemberPasskey $register): JsonResponse
    {
        $viewer = $this->viewer();

        [$passkey, $fingerprint] = $register($viewer, $request->credential(), $request->registrationOptions(), $request->session());

        PasskeyReauth::clear($request->session());

        if ($fingerprint !== null) {
            RecoveryCodesPage::reveal($request->session(), $fingerprint);
        }
        if ($fingerprint !== null || $viewer->recoveryCodes() === []) {
            RecoveryCodesPage::moveAfterRegistration($request->session());
        }

        // Logged before the fallible enqueue, which must not suppress the audit record.
        SecurityLog::event('passkey.registered', ['guard' => 'member', 'member_id' => $viewer->getKey(), 'passkey_id' => $passkey->getKey()]);
        $viewer->notify(new PasskeyRegisteredNotification($viewer->locale ?? app()->getLocale()));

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
        $viewer->notify(new PasskeyRemovedNotification($viewer->locale ?? app()->getLocale()));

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
