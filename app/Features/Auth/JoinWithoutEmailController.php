<?php

declare(strict_types=1);

namespace App\Features\Auth;

use App\Auth\External\ExternalSignInOnly;
use App\Captcha\Captcha;
use App\Compat\RouteParityRegistry;
use App\Features\Auth\Actions\RegisterWithoutEmail;
use App\Features\PasswordHelp\PasswordHelp;
use App\Features\Profile\AdministratorEdits;
use App\Features\Profile\Queries\RegistrationFields;
use App\Features\Profile\Serializers\ProfileFormSerializer;
use App\Http\Controllers\Controller;
use App\Models\InviteLink;
use App\Models\Profile;
use App\Support\Feature;
use App\Support\SurfaceResolver;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

/** The invite link that asks for no address: its page is the registration itself. */
class JoinWithoutEmailController extends Controller
{
    public function __construct(private readonly MemberCapacity $capacity, private readonly Captcha $captcha) {}

    public static function form(Request $request, InviteLink $link, Captcha $captcha): View|Response
    {
        $fields = app(RegistrationFields::class)();
        $lang = Profile::translationLang();
        $external = ExternalRegistration::shown($request, route('invite_link.show', ['token' => $link->token]), ExternalRegistration::BY_INVITE, $link->token);
        $data = [
            'external' => $external,
            'action' => route('invite_link.join', ['token' => $link->token]),
            // A link for one person is handed to that person, who can tell from the name that it is theirs.
            'inviter' => $link->max_uses === 1 ? $link->member->name : null,
            // The inviter becomes a friend, whom the person may ask to help with a forgotten password.
            'mayAskHelp' => $link->max_uses === 1 && Feature::Friend->enabled() && ! ExternalSignInOnly::inForce(),
            'honeypot' => SpamTrap::HONEYPOT,
            'captcha' => $captcha->enabled(),
            'challengeUrl' => route('altcha.challenge'),
        ];
        if (SurfaceResolver::resolve($request, 'auth') === SurfaceResolver::CLASSIC) {
            return view('auth.join', [...$data, 'fields' => $fields, 'lang' => $lang])
                ->with('pageId', RouteParityRegistry::bodyId('register.form'))
                ->with('pageClass', 'insecure_page');
        }

        return Inertia::render('auth/join', [...$data, 'fields' => ProfileFormSerializer::fields($fields, $lang), 'administratorsEdit' => AdministratorEdits::allowed()]);
    }

    public function store(Request $request, string $token, RegisterWithoutEmail $register): RedirectResponse
    {
        $back = redirect()->route('invite_link.show', ['token' => $token]);
        $link = InviteLink::open()->where('token', $token)->where('without_email', true)->first();
        if ($link === null || $this->capacity->isFull() || filled($request->input(SpamTrap::HONEYPOT))) {
            return $back;
        }

        $account = ExternalRegistration::posted($request, $back->getTargetUrl());
        try {
            $register->validate($request->all(), $account !== null);
            if (! $this->captcha->verify(is_string($payload = $request->input('altcha')) ? $payload : null)) {
                throw ValidationException::withMessages(['altcha' => __('Captcha verification failed. Please try again.')]);
            }
            try {
                [$member, $code] = $register($link, $request->all(), $account);
            } catch (UniqueConstraintViolationException) {
                // Another person took the ID, or another member a value a profile field keeps to one, at the same moment.
                $register->validate($request->all(), $account !== null);

                return $back;
            }
        } catch (ExternalAccountTaken) {
            return RegistrationController::accountTaken();
        } catch (MemberCapacityReached|RegistrationLinkUnusable) {
            return $back;
        } catch (ValidationException $e) {
            throw $e->redirectTo($back->getTargetUrl());
        }

        ExternalSignInController::login($request, $member, byAccount: $account !== null);
        $request->session()->regenerate();
        ExternalRegistration::forget($request->session());
        if (ExternalSignInOnly::inForce()) {
            return redirect()->route('home')->with('status', __('Your account is ready.'));
        }
        PasswordHelp::showNext($code);

        return redirect()->to(PasswordHelp::settingsUrl(joined: true));
    }
}
