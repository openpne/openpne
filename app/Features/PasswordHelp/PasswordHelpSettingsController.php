<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthMethods;
use App\Features\PasswordHelp\Actions\ChangePasswordHelp;
use App\Features\PasswordHelp\Actions\GivePasswordHelp;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\GivePasswordHelpRequest;
use App\Http\Requests\Member\PasswordHelpSetupRequest;
use App\Models\Member;
use App\Models\PasswordCode;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use App\Support\Feature;
use App\Support\SameOriginReferer;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** A member's own ways back in, and the members they help. */
class PasswordHelpSettingsController extends Controller
{
    public function edit(Request $request): Response
    {
        $viewer = $this->viewer();
        $own = PasswordHelper::with('helper')->where('member_id', $viewer->getKey())->get();
        $person = static fn (Member $member): array => ['id' => (int) $member->getKey(), 'name' => $member->name];

        return Inertia::render('member/config/password-help', [
            'serves' => PasswordHelp::serves($viewer),
            'loginId' => $viewer->login_id,
            'joined' => $request->boolean('joined'),
            'codeMadeAt' => PasswordCode::find($viewer->getKey())?->created_at->toIso8601String(),
            'held' => PasswordHelp::serves($viewer) && PasswordHelp::hold($viewer) !== null,
            'helpers' => $own->map(static fn (PasswordHelper $row): array => ['row' => $row->id, 'accepted' => $row->accepted_at !== null, ...$person($row->helper)])->all(),
            'candidates' => PasswordHelp::serves($viewer) && Feature::Friend->enabled()
                ? $viewer->friendships()->whereNull('owner_member_id')->whereNotIn('members.id', $own->pluck('helper_id'))->orderBy('name')->limit(200)->get()->map($person)->all()
                : [],
            // Someone a mail reaches by now needs nobody's help, so their row says nothing.
            'helping' => PasswordHelper::with('member')->where('helper_id', $viewer->getKey())->get()
                ->filter(static fn (PasswordHelper $row): bool => PasswordHelp::serves($row->member))
                ->map(static fn (PasswordHelper $row): array => ['row' => $row->id, 'accepted' => $row->accepted_at !== null, ...$person($row->member),
                    'loginId' => $row->accepted_at === null ? null : $row->member->login_id ?? $row->member->email])->values()->all(),
            'reauth' => ReauthMethods::of($viewer),
        ]);
    }

    public function newCode(PasswordHelpSetupRequest $request, ChangePasswordHelp $change): RedirectResponse
    {
        try {
            Inertia::flash('passwordCode', $change->makeCode($request->session(), $this->viewer(), $request->reauthGrant()));
        } catch (ReauthGrantRefused) {
            throw $request->reauthAgain();
        }

        return redirect()->route('member.config.password-help');
    }

    public function askHelper(PasswordHelpSetupRequest $request, ChangePasswordHelp $change): RedirectResponse
    {
        try {
            $change->askHelper($request->session(), $this->viewer(), $request->reauthGrant(), $request->integer('member_id'));
        } catch (ReauthGrantRefused) {
            throw $request->reauthAgain();
        }

        return redirect()->route('member.config.password-help');
    }

    /** By either side; during the hold only the helper leaves, so that whoever got in cannot shut out the others. */
    public function removeHelper(int $row): RedirectResponse
    {
        $viewer = $this->viewer();
        $helper = PasswordHelper::whereKey($row)->where(fn ($query) => $query->where('member_id', $viewer->getKey())->orWhere('helper_id', $viewer->getKey()))->first();
        if ($helper !== null && ($helper->helper_id === (int) $viewer->getKey() || PasswordHelp::hold($viewer) === null)) {
            $helper->delete();
            SecurityLog::event('password.helper_removed', ['member_id' => $helper->member_id, 'helper_id' => $helper->helper_id, 'actor' => (int) $viewer->getKey()]);
        }

        return redirect()->route('member.config.password-help');
    }

    public function acceptHelping(int $row): RedirectResponse
    {
        PasswordHelper::whereKey($row)->where('helper_id', $this->viewer()->getKey())->whereNull('accepted_at')->update(['accepted_at' => now()]);

        return redirect()->route('member.config.password-help');
    }

    public function give(GivePasswordHelpRequest $request, GivePasswordHelp $give): RedirectResponse
    {
        $member = Member::findOrFail($request->integer('member_id'));
        try {
            $approved = $give($request->session(), $this->viewer(), $member, $request->validated('digits'), $request->reauthGrant());
        } catch (ReauthGrantRefused) {
            throw $request->reauthAgain();
        }
        if ($approved === null) {
            throw ValidationException::withMessages(['digits' => __('The number is not right, or its time has run out. Ask them to read you the number on their screen again.')]);
        }

        return redirect()->route('member.config.password-help')->with('status', $approved->state() === 'ready'
            ? __(':name can now set a new password on their device.', ['name' => $member->name])
            : __(':name is still signed in on another device, so they can set a new password 24 hours from now, or at once if they answer there.', ['name' => $member->name]));
    }

    /** The member on a device still signed in: it is me, or stop it. */
    public function answer(Request $request, int $id): RedirectResponse
    {
        $mine = $request->validate(['answer' => ['required', 'in:mine,stop']])['answer'] === 'mine';
        $changed = PasswordHelpRequest::whereKey($id)->where('member_id', $this->viewer()->getKey())->whereNotNull('approved_at')->whereNull('used_at')->whereNull('stopped_at')
            ->when($mine, fn ($query) => $query->where('usable_at', '>', now()))
            ->update($mine ? ['usable_at' => now()] : ['stopped_at' => now()]);
        if ($changed === 1) {
            SecurityLog::event($mine ? 'password.help_confirmed' : 'password.help_stopped', ['member_id' => (int) $this->viewer()->getKey()]);
        }

        return redirect(SameOriginReferer::or($request, route('dashboard')))->with('status', $mine ? __('You can now set a new password on the device that asked.') : __('It was stopped. The password has not been changed.'));
    }
}
