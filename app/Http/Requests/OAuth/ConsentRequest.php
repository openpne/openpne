<?php

declare(strict_types=1);

namespace App\Http\Requests\OAuth;

use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\MemberNameRules;
use App\Http\Requests\Concerns\ClaimsReauthGrant;
use App\Mcp\OAuth\ConsentPage;
use App\Models\Member;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * `actor` names who the connection speaks for: `self`, `new` with a `name`, or `ai:{id}`. A refusal returns
 * to the same consent request's screen, never the client's authorize URL, which would open a new one.
 */
class ConsentRequest extends FormRequest
{
    use ClaimsReauthGrant {
        failedValidation as claimsFailedValidation;
    }

    public function authorize(): bool
    {
        return $this->user() instanceof Member;
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::OAuthConsent;
    }

    public function reauthSubject(): ?string
    {
        $id = $this->input('request');

        return is_string($id) ? $id : null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'auth_token' => ['required', 'string'],
            'request' => ['required', 'string'],
            'reauth_grant' => ['nullable', 'string'],
            'actor' => ['required', 'string', 'regex:/^(self|new|ai:[0-9]+)$/'],
            'name' => ['exclude_unless:actor,new', ...MemberNameRules::rules()],
            'read_only' => ['sometimes', 'boolean'],
            'messages' => ['sometimes', 'boolean'],
            // Only an AI account proposes, so a person's own connection would have nothing to do with it.
            'settings_only' => ['sometimes', 'boolean', Rule::when($this->input('actor') === 'self', ['declined'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['settings_only.declined' => __('Only an AI account can be connected for the site settings only.')];
    }

    /** @return 'self'|'new'|int */
    public function actor(): string|int
    {
        $actor = (string) $this->validated('actor');

        return str_starts_with($actor, 'ai:') ? (int) substr($actor, 3) : $actor;
    }

    /** @return array<string, mixed> */
    public function choice(): array
    {
        return $this->only(['actor', 'name', 'read_only', 'messages', 'settings_only']);
    }

    public function reauthAgain(): ValidationException
    {
        $exception = ValidationException::withMessages(['reauth' => self::reauthAgainMessage()]);
        $exception->response = redirect()->route('mcp.oauth.consent.show', ['request' => $this->reauthSubject()])
            ->withInput($this->choice())->withErrors($exception->errors());

        return $exception;
    }

    protected function getRedirectUrl(): string
    {
        return route('mcp.oauth.consent.show', ['request' => $this->reauthSubject()]);
    }

    protected function failedValidation(Validator $validator): void
    {
        /** @var Member $viewer */
        $viewer = $this->user();
        if (! ReauthPurpose::OAuthConsent->admits($viewer, $this->reauthSubject())) {
            throw new HttpResponseException(ConsentPage::unanswerable($this, $this->reauthSubject()));
        }

        $this->claimsFailedValidation($validator);
    }
}
