<?php

namespace App\Http\Requests\Concerns;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Support\SameOriginReferer;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A save that spends a grant (docs/internals/security.md, "Grants"). The check here only refuses
 * early; the Action claims the grant inside its own transaction.
 */
trait ClaimsReauthGrant
{
    abstract public function reauthPurpose(): ReauthPurpose;

    /** What the grant was issued for, such as the AI account a token is for; null for a purpose without one. */
    public function reauthSubject(): ?string
    {
        return null;
    }

    public function reauthGrant(): ?string
    {
        $id = $this->input('reauth_grant');

        return is_string($id) ? $id : null;
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! ReauthGrants::carried($this->session(), $this->reauthPurpose(), $this->input('reauth_grant'))) {
                $validator->errors()->add('reauth', self::reauthAgainMessage());
            }
        }];
    }

    public static function reauthAgainMessage(): string
    {
        return __('Some time has passed, so please confirm it is you again.');
    }

    /** Classic starts the check again with nothing carried over; Modern keeps its form and reopens the dialog. */
    public function reauthAgain(): ValidationException
    {
        $exception = ValidationException::withMessages(['reauth' => self::reauthAgainMessage()]);
        // A script's 422 comes from the exception handler, which flashes nothing for JSON.
        if (! $this->hasHeader('X-Inertia') && $this->expectsJson()) {
            return $exception;
        }
        $to = $this->hasHeader('X-Inertia')
            ? SameOriginReferer::or($this, $this->session()->previousUrl() ?? route('home'))
            : route('member.reauth.show', ['purpose' => $this->reauthPurpose()->value, 'subject' => $this->reauthSubject()]);

        // Answered here, not by the exception handler, which would flash the input into the session.
        $exception->response = redirect($to)->withErrors($exception->errors());

        return $exception;
    }

    protected function failedValidation(Validator $validator): void
    {
        if ($validator->errors()->has('reauth')) {
            throw $this->reauthAgain();
        }

        parent::failedValidation($validator);
    }
}
