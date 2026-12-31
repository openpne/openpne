<?php

declare(strict_types=1);

namespace App\Features\Auth;

use App\Auth\AdminEntry;
use App\Auth\Reauth\ReauthMethods;
use App\Auth\Reauth\ReauthPurpose;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAdministrator;
use App\Http\Requests\Auth\AdminEntryRequest;
use App\Http\Requests\Member\ReauthConfirmRequest;
use App\Models\Member;
use App\Support\AdminRealm;
use App\Support\SecurityLog;
use App\Support\SurfaceResolver;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** See docs/internals/administrators.md, "The panel's entry". */
class AdminEntryController extends Controller
{
    /** Whoever adds it only gets the form. */
    public const AGAIN = AdminEntry::AGAIN;

    public function show(Request $request): Response|View|RedirectResponse
    {
        $member = $request->user();
        abort_unless($member instanceof Member && $member->canAccessAdmin(), 403);

        if (AdminEntry::awaitsSecondFactor($member)) {
            return $this->secondFactorFirst($request);
        }

        $again = $request->query->has(self::AGAIN);
        if (! $again && AdminEntry::holds($request->session(), $member)) {
            return $this->onward($request);
        }

        $state = ReauthMethods::of($member);
        $external = ReauthMethods::external($state, ReauthPurpose::AdminEntry, null);
        $asked = $request->query('method');
        $classic = SurfaceResolver::resolve($request, 'auth') === SurfaceResolver::CLASSIC;
        // Modern's panel narrows these to what the device can use, which the server cannot tell.
        $usable = $classic ? ReauthMethods::usable($state, ReauthPurpose::AdminEntry) : ReauthConfirmRequest::METHODS;
        $method = is_string($asked) && in_array($asked, $usable, true) ? $asked : null;

        if ($classic) {
            $method ??= (($external['confirmed'] ?? null) === null ? null : ReauthMethods::besideAccount($usable)) ?? $usable[0] ?? null;
            $flags = $again ? [self::AGAIN => '1'] : [];

            return view('auth.admin-entry', [
                'again' => $again,
                'purpose' => ReauthPurpose::AdminEntry,
                'subject' => null,
                'loginName' => $member->email ?? $member->login_id,
                'method' => $method,
                'external' => $external,
                'pausedNote' => ReauthMethods::pausedNote($state, ReauthPurpose::AdminEntry),
                'alternatives' => array_map(
                    fn (string $other) => ['method' => $other, 'url' => route('member.admin_entry', ['method' => $other] + $flags)],
                    array_values(array_diff($usable, [$method])),
                ),
                'operation' => ['url' => route('member.admin_entry.store'), 'method' => 'post', 'fields' => ['method' => (string) $method] + $flags],
                'codeBesidePasskey' => false,
                'codeHelp' => null,
            ]);
        }

        return Inertia::render('auth/admin-entry', ['csrfToken' => csrf_token(), 'again' => $again, 'reauth' => $state, 'method' => $method]);
    }

    public function store(AdminEntryRequest $request): RedirectResponse
    {
        $member = $request->user();
        assert($member instanceof Member);

        // The proof stands, but opens nothing: the screen says what is missing.
        if (AdminEntry::awaitsSecondFactor($member)) {
            return redirect()->route('member.admin_entry');
        }

        AdminEntry::stamp($request->session(), $member);

        SecurityLog::event('admin.entered', [
            'member_id' => $member->getKey(),
            'via' => $request->reauthProof()->via(),
        ]);

        return $this->onward($request);
    }

    private function secondFactorFirst(Request $request): Response|View
    {
        // The set-up opens the entry only on the way to the panel (AdminEntry::completeSetup()).
        EnsureAdministrator::returnTo($request->session()->get('url.intended'));

        if (SurfaceResolver::resolve($request, 'auth') === SurfaceResolver::CLASSIC) {
            return view('auth.admin-two-factor', [
                'passkeyUrl' => ReauthPurpose::PasskeyAdd->classicReturnUrl(),
                'appUrl' => ReauthPurpose::MfaSetup->classicReturnUrl(),
            ]);
        }

        return Inertia::render('auth/admin-two-factor', [
            'passkeyUrl' => ReauthPurpose::PasskeyAdd->modernUrl(),
            'appUrl' => ReauthPurpose::MfaSetup->modernUrl(),
        ]);
    }

    private function onward(Request $request): RedirectResponse
    {
        $intended = $request->session()->pull('url.intended');

        return redirect()->to(is_string($intended) && AdminRealm::matchesUrl($intended) ? $intended : url('/admin'));
    }
}
