<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\Reauth\ReauthPurpose;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\AddPasswordHelperRequest;
use App\Http\Requests\Member\GivePasswordHelpRequest;
use App\Http\Requests\Member\RemovePasswordHelperRequest;
use App\Models\Member;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use App\Notifications\Member\AccountSecurityNotification;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The signed-in side: a member's helpers, and the members they help. */
class PasswordHelpersController extends Controller
{
    public function add(AddPasswordHelperRequest $request, string $subject, ChangePasswordHelpers $change): RedirectResponse
    {
        $viewer = $this->viewer();
        $helper = $change->add($viewer, (int) $subject, $request->reauthProof(), $request->session());
        if ($helper !== null) {
            SecurityLog::event('password.helper_asked', ['member_id' => (int) $viewer->getKey(), 'helper_id' => (int) $helper->getKey()]);
            PasswordHelpers::tell($viewer, 'helper_asked', $helper);
            PasswordHelpers::tell($helper, 'help_wanted', $viewer);
        }

        return $this->toSettings()->with('status', __('The request was sent. They can help once they agree.'));
    }

    public function remove(RemovePasswordHelperRequest $request, string $subject, ChangePasswordHelpers $change): RedirectResponse
    {
        $viewer = $this->viewer();
        $helper = $change->remove($viewer, (int) $subject, $request->reauthProof(), $request->session());
        if ($helper !== null) {
            $this->ended($viewer, $helper);
        }

        return $this->toSettings()->with('status', __('Removed.'));
    }

    /** Classic's form, whose two fields the check takes as one. */
    public function giveCheck(Request $request): RedirectResponse
    {
        $typed = $request->query('digits');
        $member = $request->query('member');
        $digits = preg_replace('/\s+/u', '', mb_convert_kana(mb_scrub(is_string($typed) ? $typed : ''), 'as'));
        $subject = (is_string($member) ? $member : '').'-'.$digits;
        if (ReauthPurpose::helpGiven($subject) === null) {
            return $this->toSettings()->with('error', __('Enter the 6 digits on their screen.'));
        }

        return redirect()->route('member.reauth.show', ['purpose' => ReauthPurpose::PasswordHelpGive->value, 'subject' => $subject]);
    }

    public function give(GivePasswordHelpRequest $request, string $subject, ChangePasswordHelpers $change): RedirectResponse
    {
        [$memberId, $digits] = ReauthPurpose::helpGiven($subject) ?? abort(404);
        $viewer = $this->viewer();
        $approved = $change->give($viewer, $memberId, $digits, $request->reauthProof(), $request->session());
        if ($approved === null) {
            return $this->toSettings()->with('error', __('The number is not right, or its time has run out. Ask them to read you the number on their screen again.'));
        }

        $member = $approved->member;
        $ready = $approved->state() === 'ready';
        SecurityLog::event('password.help_approved', ['member_id' => $memberId, 'helper_id' => (int) $viewer->getKey(), 'waits' => ! $ready]);
        rescue(fn () => $member->notify(new AccountSecurityNotification($ready ? 'help_approved_at_once' : 'help_approved', $approved->device, $viewer->name)));

        return $this->toSettings()->with('status', $ready
            ? __(':name can now set a new password on the screen that shows the number.', ['name' => $member->name])
            : __(':name may still be logged in on another device, so they can set a new password 24 hours from now, or at once if they answer there.', ['name' => $member->name]));
    }

    public function accept(int $member): RedirectResponse
    {
        $viewer = $this->viewer();
        if (PasswordHelper::of($member, (int) $viewer->getKey())->whereNull('accepted_at')->update(['accepted_at' => now()]) === 1) {
            SecurityLog::event('password.helper_agreed', ['member_id' => $member, 'helper_id' => (int) $viewer->getKey()]);
            PasswordHelpers::tell(Member::find($member), 'helper_agreed', $viewer);

            return $this->toSettings()->with('status', __('You agreed to help.'));
        }

        return $this->toSettings()->with('error', __('This request has already ended.'));
    }

    public function leave(int $member, ChangePasswordHelpers $change): RedirectResponse
    {
        $viewer = $this->viewer();
        $agreed = $change->leave($viewer, $member);
        if ($agreed !== null) {
            SecurityLog::event('password.helper_removed', ['member_id' => $member, 'helper_id' => (int) $viewer->getKey(), 'actor' => (int) $viewer->getKey()]);
            PasswordHelpers::tell(Member::find($member), $agreed ? 'helper_left' : 'helper_declined', $viewer);

            return $this->toSettings()->with('status', $agreed ? __('You stopped helping.') : __('You declined to help.'));
        }

        return $this->toSettings()->with('error', __('This request has already ended.'));
    }

    /** On a device still signed in: it is me, or stop it. */
    public function answer(Request $request, int $id): RedirectResponse
    {
        $mine = $request->validate(['answer' => ['required', 'in:mine,stop']])['answer'] === 'mine';
        $viewer = $this->viewer();
        $changed = PasswordHelpRequest::whereKey($id)->where('member_id', $viewer->getKey())->approved()
            ->when($mine, fn ($waiting) => $waiting->where('usable_at', '>', now()))
            ->update($mine ? ['usable_at' => now()] : ['stopped_at' => now()]);
        if (! $mine) {
            // Whoever asked may have asked more than once.
            PasswordHelpRequest::where('member_id', $viewer->getKey())->whereNull('used_at')->whereNull('stopped_at')->update(['stopped_at' => now()]);
        }
        if ($changed === 1) {
            SecurityLog::event($mine ? 'password.help_confirmed' : 'password.help_stopped', ['member_id' => (int) $viewer->getKey()]);

            return $this->toSettings()->with('status', $mine
                ? __('You can now set a new password on the device that asked.')
                : (PasswordHelpers::hold($viewer) === null
                    ? __('It was stopped, and the password is as it was. If you do not know why your helper confirmed it, remove them below.')
                    : __('It was stopped, and the password is as it was. If you do not know why your helper confirmed it, end your %friend% link with them. They then no longer help.')));
        }

        $asked = PasswordHelpRequest::whereKey($id)->where('member_id', $viewer->getKey())->first();

        return match (true) {
            $asked?->used_at !== null => $this->toSettings()->with('error', __('It was too late: the password has been changed already.')),
            $mine && $asked?->state() === 'ready' => $this->toSettings()->with('status', __('You can now set a new password on the device that asked.')),
            default => $this->toSettings()->with('status', __('This request has already ended.')),
        };
    }

    private function ended(Member $member, Member $helper): void
    {
        SecurityLog::event('password.helper_removed', ['member_id' => (int) $member->getKey(), 'helper_id' => (int) $helper->getKey(), 'actor' => (int) $member->getKey()]);
        PasswordHelpers::tell($helper, 'help_ended', $member);
    }

    private function toSettings(): RedirectResponse
    {
        return redirect()->to(PasswordHelp::settingsUrl());
    }
}
