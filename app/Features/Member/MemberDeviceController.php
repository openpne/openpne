<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Auth\MemberSessions;
use App\Auth\SessionRevocation;
use App\Features\Member\Actions\LogOutOtherDevices;
use App\Features\Member\Serializers\MemberDeviceSerializer;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Notifications\NotificationTarget;
use App\Http\Controllers\Controller;
use App\Support\SecurityLog;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Neither sign-out asks for an identity check, since ending a sign-in opens nothing
 * (docs/internals/sessions.md, "The device list").
 */
class MemberDeviceController extends Controller
{
    public function edit(Request $request, ConsumeNotificationRows $feedRows): InertiaResponse
    {
        $feedRows->markTargetsRead((int) $this->viewer()->getKey(), NotificationTarget::devices());

        return Inertia::render('member/config/devices', MemberDeviceSerializer::state($this->viewer(), $request->session()));
    }

    public function destroy(Request $request, string $device): RedirectResponse
    {
        $viewer = $this->viewer();
        // The device in use logs out through /logout, which also clears its cookies.
        abort_if($device === MemberSessions::currentKey($request->session()), 404);

        if (! SessionRevocation::revokeLogin($viewer, $device, $request->session())) {
            return $this->devicesRedirect($request, __('That device was already logged out.'));
        }

        SecurityLog::event('session.revoked', ['guard' => 'member', 'member_id' => $viewer->getKey(), 'scope' => 'device']);

        return $this->devicesRedirect($request, __('The device has been logged out.'));
    }

    public function destroyOthers(Request $request, LogOutOtherDevices $logOut): RedirectResponse
    {
        $viewer = $this->viewer();

        try {
            $logOut($viewer, $request->session());
        } catch (AuthenticationException $e) {
            // The session's credential no longer holds: end it here, not on the next request.
            Auth::guard('member')->logout();
            $request->session()->invalidate();

            throw $e;
        }

        SecurityLog::event('session.revoked', ['guard' => 'member', 'member_id' => $viewer->getKey(), 'scope' => 'others']);

        return $this->devicesRedirect($request, __('Your other devices have been logged out.'));
    }

    private function devicesRedirect(Request $request, string $status): RedirectResponse
    {
        return redirect()->to(MemberConfigCategory::devicesUrl($request))->with('status', $status);
    }
}
