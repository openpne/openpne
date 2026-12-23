<?php

declare(strict_types=1);

namespace App\Queue;

use Illuminate\Queue\Connectors\ConnectorInterface;

class DeferredConnector implements ConnectorInterface
{
    /** @param  array<string, mixed>  $config */
    public function connect(array $config): DeferredQueue
    {
        return new DeferredQueue($config['after_commit'] ?? null);
    }
}
