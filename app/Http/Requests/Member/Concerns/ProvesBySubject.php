<?php

declare(strict_types=1);

namespace App\Http\Requests\Member\Concerns;

use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthTargetGone;
use App\Auth\Reauth\RequiresReauth;
use App\Features\PasswordHelp\PasswordHelp;
use App\Models\Member;
use Illuminate\Http\Exceptions\HttpResponseException;

/** An operation run by its own check, whose subject is in the address. */
trait ProvesBySubject
{
    use RequiresReauth;

    abstract public function reauthPurpose(): ReauthPurpose;

    public function authorize(): bool
    {
        $viewer = $this->user();
        if (! $viewer instanceof Member) {
            return false;
        }
        if (! $this->reauthPurpose()->admits($viewer, $this->reauthSubject())) {
            $why = $this->reauthPurpose()->refusedBecause($viewer, $this->reauthSubject());
            throw $why === null ? new ReauthTargetGone : new HttpResponseException(redirect()->to($this->settingsUrl())->with('error', $why));
        }

        return true;
    }

    protected function settingsUrl(): string
    {
        return PasswordHelp::settingsUrl();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->reauthRules();
    }

    /** By the action, under the locks of both members. */
    protected function verifiesReauthInAction(): bool
    {
        return true;
    }

    protected function reauthSubject(): ?string
    {
        return (string) $this->route('subject');
    }
}
