<?php

declare(strict_types=1);

namespace App\Http\Requests\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\ExternalAccounts;
use App\Http\Requests\Member\Concerns\ProvesBySubject;
use Illuminate\Foundation\Http\FormRequest;

class DisconnectExternalAccountRequest extends FormRequest
{
    use ProvesBySubject;

    public function reauthPurpose(): ReauthPurpose
    {
        return ReauthPurpose::ExternalAccountDisconnect;
    }

    protected function settingsUrl(): string
    {
        return ExternalAccounts::settingsUrl();
    }
}
