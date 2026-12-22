<?php

namespace App\Actions\Fortify\Responses;

use App\Features\Auth\ResetPasswordController;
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
        throw ValidationException::withMessages(['email' => __($this->status)])
            ->redirectTo(ResetPasswordController::form($request));
    }
}
