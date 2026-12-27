<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

trait HoldsChannels
{
    /** @var list<string>|null */
    private ?array $heldChannels = null;

    /** @param  list<string>  $channels */
    public function on(array $channels): static
    {
        $this->heldChannels = $channels;

        return $this;
    }
}
