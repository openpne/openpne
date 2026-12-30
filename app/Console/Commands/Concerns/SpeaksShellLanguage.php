<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Console\Commands\CheckCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

/** Texts of lang/<locale>/console.php in the language of the shell, or else the site's. */
trait SpeaksShellLanguage
{
    /** @param  array<string, string|int>  $replace */
    private function text(string $key, array $replace = []): string
    {
        $locale = CheckCommand::shellLocale() ?? (config('app.locale') === 'ja' ? 'ja' : 'en');

        return (string) trans('console.'.self::TEXTS.'.'.$key, $replace, $locale);
    }

    /** @param  array<string, string|int>  $replace */
    private function say(string $key, array $replace = [], string $style = 'line'): void
    {
        $this->{$style}(OutputFormatter::escape($this->text($key, $replace)));
    }

    /** @param  array<string, string|int>  $replace */
    private function refuse(string $key, array $replace = []): int
    {
        $this->getOutput()->getErrorStyle()->error($this->text($key, $replace));

        return self::FAILURE;
    }
}
