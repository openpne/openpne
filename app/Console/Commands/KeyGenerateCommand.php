<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Foundation\Console\KeyGenerateCommand as FrameworkKeyGenerateCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * The framework's own looks for the key right after `APP_KEY=`, so it changes nothing where the value stands in quotes,
 * as `openpne:setup` and `openpne:replace-keys` write it.
 */
#[AsCommand(name: 'key:generate')]
class KeyGenerateCommand extends FrameworkKeyGenerateCommand
{
    /**
     * The framework asks in production alone. A key in use is asked about everywhere: what it encrypted is unreadable
     * without it, and an older Docker image runs this at each start where the key stands in quotes.
     */
    public function confirmToProceed($warning = 'A new key makes what is encrypted unreadable', $callback = true)
    {
        return parent::confirmToProceed($warning, $callback);
    }

    protected function keyReplacementPattern(): string
    {
        return '/^APP_KEY=(["\']?)'.preg_quote((string) config('app.key'), '/').'\1(?=[\s#]|\z)/m';
    }
}
