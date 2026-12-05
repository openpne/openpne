<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\RequiresReauth;
use App\Features\Auth\AdminEntryController;
use App\Http\Requests\Member\ReauthConfirmRequest;
use App\Models\Member;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class AdminEntryRequest extends FormRequest
{
    use RequiresReauth {
        passedValidation as verifyReauth;
    }

    public function authorize(): bool
    {
        $member = $this->user();

        return $member instanceof Member && $member->canAccessPanel(Filament::getPanel('admin'));
    }

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::AdminEntry;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->reauthRules();
    }

    protected function passedValidation(): void
    {
        try {
            $this->verifyReauth();
        } catch (ValidationException $e) {
            throw $e->redirectTo($this->getRedirectUrl());
        }
    }

    /** Back to the method the member was using, as both surfaces show one at a time. */
    protected function getRedirectUrl(): string
    {
        $method = $this->input('method');

        return route('member.admin_entry', array_filter([
            'method' => is_string($method) && in_array($method, ReauthConfirmRequest::METHODS, true) ? $method : null,
            AdminEntryController::AGAIN => $this->boolean(AdminEntryController::AGAIN) ? '1' : null,
        ], fn (?string $value) => $value !== null));
    }
}
