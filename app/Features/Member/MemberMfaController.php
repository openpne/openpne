<?php

namespace App\Features\Member;

use App\Auth\AdminEntry;
use App\Auth\Reauth\ReauthGrantRefused;
use App\Features\Member\Actions\ConfirmMemberMfa;
use App\Features\Member\Actions\DisableMemberMfa;
use App\Features\Member\Serializers\MemberMfaSerializer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\ConfirmMfaRequest;
use App\Http\Requests\Member\DisableMfaRequest;
use App\Notifications\Member\MfaDisabledNotification;
use App\Notifications\Member\MfaEnabledNotification;
use App\Support\SecurityLog;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/** See docs/internals/security.md, "Member two-factor authentication". */
class MemberMfaController extends Controller
{
    public function edit(Request $request): InertiaResponse
    {
        return Inertia::render('member/config/mfa', MemberMfaSerializer::state($this->viewer(), $request->session()));
    }

    public function confirm(ConfirmMfaRequest $request, ConfirmMemberMfa $confirm): Response
    {
        $viewer = $this->viewer();

        try {
            [$fingerprint, $undo] = $confirm($viewer, (string) $request->validated('code'), $request->session(), $request->reauthGrant());
        } catch (ReauthGrantRefused) {
            throw $request->reauthAgain();
        } catch (MfaAlreadyConfirmed) {
            // The browser shows this answer in place of the first one's, so it leads where that one did, with what it flashed.
            $request->session()->reflash();

            return RecoveryCodesPage::arrivedFrom($request->session()) === 'mfa' ? RecoveryCodesPage::redirect($request) : $this->mfaRedirect($request);
        } catch (MfaSetupCodeRejected $e) {
            $error = __('The authenticator app code is incorrect.');

            // Modern still shows the set-up it was answered with; Classic shows it again, never from a GET.
            if (SurfaceResolver::resolve($request, 'member') !== SurfaceResolver::CLASSIC) {
                throw ValidationException::withMessages(['code' => $error]);
            }

            return MfaSetupPage::classic($e->setup, $request->reauthGrant(), $error);
        }

        $moves = $fingerprint !== null || $viewer->recoveryCodes() === [];
        if ($fingerprint !== null) {
            RecoveryCodesPage::reveal($request->session(), $fingerprint);
        }
        if ($moves) {
            RecoveryCodesPage::arriveFromConfirm($request->session());
        }

        // Logged before the enqueue, whose failure is reported: the app is set up by now.
        SecurityLog::event('mfa.enabled', ['guard' => 'member', 'member_id' => $viewer->getKey()]);
        RecoveryCodesPage::leadToPanel($request->session(), AdminEntry::completeSetup($request->session(), $viewer));
        rescue(fn () => ($viewer->isReachedByMail() ? Notification::route('mail', $undo->email) : $viewer)->notify(new MfaEnabledNotification($undo->rawToken, $viewer->locale ?? app()->getLocale())));

        $status = __('The authenticator app has been set up.');

        return $moves ? RecoveryCodesPage::redirect($request)->with('status', $status) : $this->mfaRedirect($request, $status);
    }

    public function disable(DisableMfaRequest $request, DisableMemberMfa $disable): RedirectResponse
    {
        $viewer = $this->viewer();

        $version = $request->input('version');
        $wasEnabled = $disable($viewer, $request->reauthProof(), $request->session(), is_string($version) ? $version : null);

        if (! $wasEnabled) {
            return $this->mfaRedirect($request);
        }

        // Logged before the enqueue, whose failure is reported: the app is removed by now.
        SecurityLog::event('mfa.disabled', ['guard' => 'member', 'member_id' => $viewer->getKey()]);
        rescue(fn () => $viewer->notify(new MfaDisabledNotification($viewer->locale ?? app()->getLocale())));

        $status = __('The authenticator app has been removed.');

        // The codes went with the factor, so a member a passkey still protects is told where to make new ones.
        $factorRemains = $viewer->holdsSecondFactor();
        if ($factorRemains) {
            RecoveryCodesPage::noticeAfterRemoval($request->session(), 'unusable');
        }

        // Modern's detail page in its disabled state reads as a restart, so without that notice to
        // carry the member lands on the hub.
        if ($factorRemains || SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC) {
            return $this->mfaRedirect($request, $status);
        }

        return redirect()->route('member.config')->with('status', $status);
    }

    private function mfaRedirect(Request $request, ?string $status = null): RedirectResponse
    {
        $redirect = SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC
            ? redirect()->route('member.config', ['category' => MemberConfigCategory::Mfa->value])
            : redirect()->route('member.config.mfa.edit');

        return $status === null ? $redirect : $redirect->with('status', $status);
    }
}
