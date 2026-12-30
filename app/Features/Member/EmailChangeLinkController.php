<?php

namespace App\Features\Member;

use App\Auth\External\ExternalSignInOnly;
use App\Features\Member\Actions\CancelEmailChange;
use App\Features\Member\Actions\ConfirmEmailChange;
use App\Http\Controllers\Controller;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Notifications\Member\AccountSecurityNotification;
use App\Rules\NewEmailAddress;
use App\Support\SecurityLog;
use App\Support\SurfaceResolver;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** Guest-reachable and token-gated, since the member may open the link on another device. */
class EmailChangeLinkController extends Controller
{
    /** GET only renders: a mail scanner or link prefetch must not consume the token. */
    public function confirmEmailForm(Request $request, string $token): View|RedirectResponse|InertiaResponse
    {
        $pending = $this->pendingEmailChange($token);
        if ($pending === null || ! NewEmailAddress::accepts($pending->new_email)) {
            return $this->leave(__('This email-change link is no longer valid.'));
        }

        if ($wrongMember = $this->rejectIfDifferentMember($pending)) {
            return $wrongMember;
        }

        $shown = ['token' => $token, 'newEmail' => $pending->new_email, 'adding' => blank(Member::whereKey($pending->member_id)->value('email'))];

        // The Modern page is the auth shell, since this landing must be guest-safe.
        if (SurfaceResolver::resolve($request, 'member') === SurfaceResolver::MODERN) {
            return Inertia::render('auth/email-change-confirm', $shown);
        }

        // The body class tracks the actual auth state, so the OpenPNE 3 skin styles a page the shell's
        // nav matches.
        return view('member.email-change-confirm', $shown)
            ->with('pageId', 'page_member_emailChangeConfirm')
            ->with('pageClass', auth()->check() ? 'secure_page' : 'insecure_page');
    }

    public function confirmEmail(Request $request, string $token, ConfirmEmailChange $confirm): RedirectResponse
    {
        $pending = $this->pendingEmailChange($token);
        if ($pending === null) {
            return $this->leave(__('This email-change link is no longer valid.'));
        }

        if ($wrongMember = $this->rejectIfDifferentMember($pending)) {
            return $wrongMember;
        }

        // The address may have been claimed since the request; the unique violation at commit is the
        // final guard, and either way the dead token is burned.
        if (Member::whereRaw('lower(email) = ?', [$pending->new_email])->whereKeyNot($pending->member_id)->exists()) {
            $this->burn($pending);

            return $this->leave(__('That email address is no longer available.'));
        }

        // Read before the swap: the log names both addresses.
        $oldEmail = Member::whereKey($pending->member_id)->value('email');

        try {
            $member = $confirm($pending);
        } catch (UniqueConstraintViolationException) {
            $this->burn($pending);

            return $this->leave(__('That email address is no longer available.'));
        }

        // A concurrent cancel or revocation voided the pending change between the lookup
        // above and the commit, or its address is one NewEmailAddress refuses — the login identifier was
        // not touched, so surface it as a dead link.
        if ($member === null) {
            return $this->leave(__('This email-change link is no longer valid.'));
        }

        SecurityLog::event('email.changed', [
            'guard' => 'member',
            'member_id' => $member->getKey(),
            'old_email' => $oldEmail,
            'new_email' => $member->email,
        ]);

        $first = blank($oldEmail);
        if ($first) {
            rescue(fn () => $member->notify(new AccountSecurityNotification('address_added')));
        }

        // The confirmation already revoked this session; logging out drops the stale guard state and cookie.
        if (Auth::guard('member')->id() === $member->getKey()) {
            Auth::guard('member')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('login')
            ->with('status', match (true) {
                ExternalSignInOnly::inForce() => $first ? __('Your email address has been added.') : __('Your email address has been changed. Please sign in again.'),
                $first => __('Your email address has been added. You can sign in with it, or with your login ID.'),
                default => __('Your email address has been changed. Please sign in with your new address.'),
            });
    }

    /**
     * No member match: the cancel token proves control of the old address, and cancelling only voids a
     * pending change. GET only renders: a prefetch must not void the change.
     */
    public function cancelEmailForm(Request $request, string $token): View|RedirectResponse|InertiaResponse
    {
        $pending = $this->pendingEmailChangeByCancelToken($token);
        if ($pending === null) {
            return $this->nothingToCancel();
        }

        if (SurfaceResolver::resolve($request, 'member') === SurfaceResolver::MODERN) {
            return Inertia::render('auth/email-change-cancel', ['token' => $token, 'newEmail' => $pending->new_email]);
        }

        return view('member.email-change-cancel', ['token' => $token, 'newEmail' => $pending->new_email])
            ->with('pageId', 'page_member_emailChangeCancel')
            ->with('pageClass', auth()->check() ? 'secure_page' : 'insecure_page');
    }

    public function cancelEmail(string $token, CancelEmailChange $cancel): RedirectResponse
    {
        $pending = $this->pendingEmailChangeByCancelToken($token);
        if ($pending === null || ! $cancel($pending)) {
            return $this->nothingToCancel();
        }

        SecurityLog::event('email.change_cancelled', [
            'guard' => 'member',
            'member_id' => $pending->member_id,
            'new_email' => $pending->new_email,
        ]);

        return $this->leave(__('The email-address change has been cancelled.'));
    }

    /**
     * The row is gone whether the change was cancelled, replaced, left to expire or confirmed, so the
     * answer claims none of them and names the way out for a member whose address did change.
     */
    private function nothingToCancel(): RedirectResponse
    {
        return $this->leave(__('This link no longer cancels anything: it was already used, was replaced, has expired, or the change is complete. If you can no longer sign in with this address, contact the site administrator.'));
    }

    /** The login page sends a signed-in member on, without the status. */
    private function leave(string $status): RedirectResponse
    {
        return redirect()->route(Auth::guard('member')->check() ? 'home' : 'login')->with('status', $status);
    }

    /** Matched on the token as well: a re-request rewrites the row in place, and the change it now holds stays. */
    private function burn(EmailChangeRequest $pending): void
    {
        EmailChangeRequest::whereKey($pending->getKey())->where('token', $pending->token)->delete();
    }

    /** A guest or the subject proceeds; a different logged-in member is turned away. */
    private function rejectIfDifferentMember(EmailChangeRequest $pending): ?RedirectResponse
    {
        $current = Auth::guard('member')->id();
        if ($current !== null && (int) $current !== (int) $pending->member_id) {
            return redirect()->route('home')
                ->with('status', __('This confirmation link is for a different account. Please sign out and open it again.'));
        }

        return null;
    }

    private function pendingEmailChange(string $rawToken): ?EmailChangeRequest
    {
        return $this->livePendingEmailChange('token', $rawToken);
    }

    private function pendingEmailChangeByCancelToken(string $rawToken): ?EmailChangeRequest
    {
        return $this->livePendingEmailChange('cancel_token', $rawToken);
    }

    private function livePendingEmailChange(string $column, string $rawToken): ?EmailChangeRequest
    {
        $row = EmailChangeRequest::where($column, hash('sha256', $rawToken))->first();
        $member = $row === null ? null : Member::find($row->member_id);

        return $member !== null && $row?->isLiveFor($member) === true ? $row : null;
    }
}
