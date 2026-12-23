<?php

declare(strict_types=1);

namespace App\Notifications;

/** A notice sent to the address its member held when it was made, whatever a queue sees by the time it is sent. */
interface HeldAddress
{
    public function heldAddress(): ?string;
}
