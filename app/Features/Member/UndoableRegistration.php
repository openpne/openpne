<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Models\SecondFactorUndo;
use App\Models\Vendor\Passkey;

/** A second factor the member still holds, with the record of its registration. */
final readonly class UndoableRegistration
{
    /** @param  Passkey|null  $passkey  null for the authenticator app */
    public function __construct(public SecondFactorUndo $record, public ?Passkey $passkey) {}

    public function label(): string
    {
        if ($this->passkey === null) {
            return __('Authenticator app');
        }

        return $this->passkey->name === '' ? __('Passkey') : __('Passkey (:name)', ['name' => $this->passkey->name]);
    }
}
