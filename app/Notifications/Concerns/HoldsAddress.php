<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

trait HoldsAddress
{
    // Its default is what a job queued before this existed reads.
    private ?string $address = null;

    public function sentTo(?string $address): static
    {
        $this->address = $address;

        return $this;
    }

    public function heldAddress(): ?string
    {
        return $this->address;
    }
}
