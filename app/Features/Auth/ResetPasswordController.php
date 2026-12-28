<?php

declare(strict_types=1);

namespace App\Features\Auth;

use App\Models\Member;
use App\Rules\MailableEmailAddress;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\CompletePasswordReset;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Laravel\Fortify\Contracts\PasswordResetResponse;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\NewPasswordController;

/**
 * Fortify's own, taking an address with misplaced dots and naming the form a refused reset returns to:
 * the session does not record that form's URL (docs/internals/security.md, "Response headers").
 */
class ResetPasswordController extends NewPasswordController
{
    /** @throws ValidationException */
    public function store(Request $request): Responsable
    {
        try {
            return $this->reset($request);
        } catch (ValidationException $e) {
            throw $e->redirectTo(self::form($request));
        }
    }

    /** The parent's store(), whose inline `email` rule refuses an address the link was sent to. */
    private function reset(Request $request): Responsable
    {
        if (is_string($email = $request->input(Fortify::email()))) {
            $request->merge([Fortify::email() => Str::lower($email)]);
        }

        $request->validate([
            'token' => ['required', 'string'],
            Fortify::email() => ['required', new MailableEmailAddress],
            'password' => 'required',
        ]);

        $status = $this->broker()->reset(
            $request->only(Fortify::email(), 'password', 'password_confirmation', 'token'),
            function (Member $member) use ($request): void {
                app(ResetsUserPasswords::class)->reset($member, $request->all());

                app(CompletePasswordReset::class)($this->guard, $member);
            },
        );

        return $status === Password::PASSWORD_RESET
            ? app(PasswordResetResponse::class, ['status' => $status])
            : app(FailedPasswordResetResponse::class, ['status' => $status]);
    }

    /** The form of the posted link, or the request form for a post that names no link. */
    public static function form(Request $request): string
    {
        $token = $request->input('token');
        $email = $request->input('email');

        return is_string($token) && preg_match('/\A[A-Za-z0-9-]+\z/', $token) === 1
            ? route('password.reset', ['token' => $token] + (is_string($email) ? ['email' => $email] : []))
            : route('password.request');
    }
}
