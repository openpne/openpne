<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Auth\External\ExternalSignInOnly;
use App\Features\Member\Actions\UndoSecondFactor;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\SecondFactorUndo;
use App\Notifications\Member\SecondFactorUndoneNotification;
use App\Support\LocalizedDate;
use App\Support\SecurityLog;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** Guest-reachable and token-gated, as the other mailed links are (docs/internals/security.md, "Taking back a registration"). */
class SecondFactorUndoController extends Controller
{
    /** GET only renders: a mail scanner or link prefetch must take nothing back. */
    public function show(Request $request, string $token): View|RedirectResponse|InertiaResponse
    {
        $undo = UndoableRegistrations::find($token);
        $member = $undo === null ? null : Member::find($undo->member_id);
        $registrations = $undo === null || $member === null ? collect() : UndoableRegistrations::from($undo, $member);
        if ($undo === null || $registrations->isEmpty()) {
            return $this->nothingToUndo();
        }

        if ($wrongMember = $this->rejectIfDifferentMember($undo)) {
            return $wrongMember;
        }

        $props = [
            'token' => $token,
            'registrations' => $registrations->map($this->row(...))->all(),
            'includesLater' => $registrations->contains(fn (UndoableRegistration $registration): bool => $registration->record->id !== $undo->id),
            'earlier' => UndoableRegistrations::before($undo, $member)->map($this->row(...))->all(),
        ];

        if (SurfaceResolver::resolve($request, 'member') === SurfaceResolver::MODERN) {
            return Inertia::render('auth/second-factor-undo', $props);
        }

        return view('member.second-factor-undo', $props)
            ->with('pageId', 'page_member_secondFactorUndo')
            ->with('pageClass', auth()->check() ? 'secure_page' : 'insecure_page');
    }

    public function store(Request $request, string $token, UndoSecondFactor $undoFactor): RedirectResponse
    {
        $undo = UndoableRegistrations::find($token);
        if ($undo === null) {
            return $this->nothingToUndo();
        }

        if ($wrongMember = $this->rejectIfDifferentMember($undo)) {
            return $wrongMember;
        }

        $undone = $undoFactor($undo);
        if ($undone === null) {
            return $this->nothingToUndo();
        }
        [$member, $registrations, $earlierRemains] = $undone;

        // Logged before the fallible enqueue, which must not suppress the audit record.
        foreach ($registrations as $registration) {
            $about = ['guard' => 'member', 'member_id' => $member->getKey(), 'via' => 'mail_link'];
            $registration->passkey === null
                ? SecurityLog::event('mfa.disabled', $about)
                : SecurityLog::event('passkey.removed', $about + ['passkey_id' => $registration->passkey->getKey()]);
        }

        // The undo already revoked this session; logging out drops the stale guard state and cookie.
        if (Auth::guard('member')->id() === $member->getKey()) {
            Auth::guard('member')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        // The registrations are gone by now, so a failed enqueue is reported rather than shown as a failed undo.
        rescue(fn () => $member->notify(new SecondFactorUndoneNotification($member->locale ?? app()->getLocale())));

        if (ExternalSignInOnly::inForce()) {
            return redirect()->route('login')->with('status', $earlierRemains
                ? __('The registration has been cancelled and every device logged out. An earlier registration is still there: if you do not recognize it either, cancel it from its own mail too.')
                : __('The registration has been cancelled and every device logged out.'));
        }

        return redirect()->route('password.request')->with('status', $earlierRemains
            ? __('The registration has been cancelled and every device logged out. An earlier registration is still there: if you do not recognize it either, cancel it from its own mail first. The previous password no longer works, so please set a new one.')
            : __('The registration has been cancelled and every device logged out. The previous password no longer works, so please set a new one now.'));
    }

    /** @return array{id: int, label: string, at: string, device: string} */
    private function row(UndoableRegistration $registration): array
    {
        return [
            'id' => $registration->record->id,
            'label' => $registration->label(),
            'at' => LocalizedDate::dateTime($registration->record->created_at),
            'device' => $registration->record->device ?? __('Unknown device'),
        ];
    }

    /** The answer claims no one reason, since a link's row goes whichever it was. */
    private function nothingToUndo(): RedirectResponse
    {
        // The login page sends a signed-in member on, without the status.
        return redirect()->route(Auth::guard('member')->check() ? 'home' : 'login')
            ->with('status', __('This link no longer cancels anything: it was already used, has expired, what it was for is already removed, or the email address has changed. If you can no longer log in, contact the site administrator.'));
    }

    private function rejectIfDifferentMember(SecondFactorUndo $undo): ?RedirectResponse
    {
        $current = Auth::guard('member')->id();
        if ($current !== null && (int) $current !== $undo->member_id) {
            return redirect()->route('home')
                ->with('status', __('This confirmation link is for a different account. Please sign out and open it again.'));
        }

        return null;
    }
}
