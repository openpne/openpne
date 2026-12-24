<?php

namespace App\Actions\Fortify\Responses;

use App\Features\Auth\ResetPasswordController;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Symfony\Component\HttpFoundation\Response;

/** The broker's refusal, answered as the form's validation errors are. */
class RefusedPasswordResetResponse implements FailedPasswordResetResponse
{
    public function __construct(private readonly string $status) {}

    /** @throws ValidationException */
    public function toResponse($request): Response
    {
        // An address without an account reads as a spent link, so that the form does not tell who has one.
        $status = $this->status === Password::INVALID_USER ? Password::INVALID_TOKEN : $this->status;

        throw ValidationException::withMessages(['email' => __($status)])
            ->redirectTo(ResetPasswordController::form($request));
    }
}
