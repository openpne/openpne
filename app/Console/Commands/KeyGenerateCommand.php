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
    protected function keyReplacementPattern(): string
    {
        return '/^APP_KEY=(["\']?)'.preg_quote((string) config('app.key'), '/').'\1(?=\s|\z)/m';
    }
}
