<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\Reauth\ReauthMethods;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\ChangePasswordCodeRequest;
use App\Models\PasswordCode;
use App\Notifications\Member\AccountSecurityNotification;
use App\Support\SecurityLog;
use App\Support\UserAgentLabel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The member's own code, in the settings. */
class PasswordCodeController extends Controller
{
    public function edit(Request $request): Response
    {
        $viewer = $this->viewer();

        return Inertia::render('member/config/password-help', [
            'offered' => PasswordHelp::offeredTo($viewer),
            'loginId' => $viewer->login_id,
            'joined' => $request->boolean('joined'),
            'codeMadeAt' => PasswordCode::usable()->find($viewer->getKey())?->created_at->toIso8601String(),
            'codeExpired' => PasswordCode::where('expires_at', '<=', now())->whereKey($viewer->getKey())->exists(),
            ...PasswordHelpers::page($viewer, classic: false),
            'reauth' => ReauthMethods::of($viewer),
        ]);
    }

    public function newCode(ChangePasswordCodeRequest $request, MakePasswordCode $make): RedirectResponse
    {
        $viewer = $this->viewer();
        $code = $make($viewer, $request->reauthProof(), $request->session());
        SecurityLog::event('password.code_made', ['member_id' => (int) $viewer->getKey()]);
        rescue(fn () => $viewer->notify(new AccountSecurityNotification('code_made', UserAgentLabel::for($request->userAgent()))));
        PasswordHelp::showNext($code);

        return redirect()->to(PasswordHelp::settingsUrl());
    }
}
