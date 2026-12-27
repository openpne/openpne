<?php

declare(strict_types=1);

namespace App\Features\Auth;

use App\Captcha\Captcha;
use App\Features\Auth\Actions\RegisterWithoutEmail;
use App\Features\Profile\Queries\RegistrationFields;
use App\Features\Profile\Serializers\ProfileFormSerializer;
use App\Http\Controllers\Controller;
use App\Models\InviteLink;
use App\Models\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The invite link that asks for no address: its page is the registration itself. */
class JoinWithoutEmailController extends Controller
{
    public function __construct(private readonly MemberCapacity $capacity, private readonly Captcha $captcha) {}

    public static function form(InviteLink $link, Captcha $captcha): Response
    {
        return Inertia::render('auth/join', [
            'action' => route('invite_link.join', ['token' => $link->token]),
            // A link for one person is handed to that person, who should know whose it is before accepting their help.
            'inviter' => $link->max_uses === 1 ? $link->member->name : null,
            'offersHelp' => $link->max_uses === 1 && $link->offers_help,
            'fields' => ProfileFormSerializer::fields(app(RegistrationFields::class)(), Profile::translationLang()),
            'honeypot' => SpamTrap::HONEYPOT,
            'captcha' => $captcha->enabled(),
            'challengeUrl' => route('altcha.challenge'),
        ]);
    }

    public function store(Request $request, string $token, RegisterWithoutEmail $register): RedirectResponse
    {
        $back = redirect()->route('invite_link.show', ['token' => $token]);
        $link = InviteLink::open()->where('token', $token)->where('without_email', true)->first();
        if ($link === null || $this->capacity->isFullForCompletion() || filled($request->input(SpamTrap::HONEYPOT))) {
            return $back;
        }

        try {
            $register->validate($request->all());
            if (! $this->captcha->verify(is_string($payload = $request->input('altcha')) ? $payload : null)) {
                throw ValidationException::withMessages(['altcha' => __('Captcha verification failed. Please try again.')]);
            }
            [$member, $code] = $register($link, $request->all(), $request->boolean('takes_help'));
        } catch (MemberCapacityReached|RegistrationLinkUnusable) {
            return $back;
        } catch (ValidationException $e) {
            throw $e->redirectTo($back->getTargetUrl());
        }

        Auth::login($member);
        $request->session()->regenerate();
        Inertia::flash('passwordCode', $code);

        return redirect()->route('member.config.password-help', ['joined' => 1]);
    }
}
