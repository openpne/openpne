<?php

declare(strict_types=1);

namespace App\Features\Auth;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Http\Controllers\NewPasswordController;

/**
 * Fortify's own, naming the form a refused reset returns to: the session does not record that
 * form's URL (docs/internals/security.md, "Response headers").
 */
class ResetPasswordController extends NewPasswordController
{
    /** @throws ValidationException */
    public function store(Request $request): Responsable
    {
        try {
            return parent::store($request);
        } catch (ValidationException $e) {
            throw $e->redirectTo(self::form($request));
        }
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
