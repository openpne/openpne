<?php

declare(strict_types=1);

namespace App\Translation;

use App\Services\TermService;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Translation\Translator;

/**
 * Wraps the framework Translator so that `%name%` placeholders in resolved
 * messages are substituted with the administrator-configured term values.
 */
class TermTranslator extends Translator
{
    public function __construct(
        Loader $loader,
        string $locale,
        private readonly TermService $terms,
    ) {
        parent::__construct($loader, $locale);
    }

    /** Terms go in before the replacements, which can be what a member wrote and must come out as written. */
    public function get($key, array $replace = [], $locale = null, $fallback = true): string|array
    {
        $line = parent::get($key, [], $locale, $fallback);

        if (is_string($line)) {
            $locale ??= $this->locale;
            if ($replace === []) {
                return $this->terms->replace($line, $locale);
            }

            // A term's own colon is held back, or an administrator's `Dear:name` would take the value.
            $line = preg_replace_callback(
                '/%[a-zA-Z_]+%/',
                fn (array $term): string => str_replace(':', "\0", $this->terms->replace($term[0], $locale)),
                $line,
            ) ?? $line;

            return str_replace("\0", ':', $this->makeReplacements($line, $replace));
        }

        return $replace === [] ? $line : parent::get($key, $replace, $locale, $fallback);
    }

    /**
     * Mirror the parent's existence check using the raw `parent::get()` result.
     * The framework's `has()` is `$this->get(...) !== $key` and would otherwise
     * see a placeholder-substituted line and report a false positive for keys
     * that have no JSON entry but happen to contain `%name%` tokens.
     */
    public function has($key, $locale = null, $fallback = true): bool
    {
        $handleMissingTranslationKeys = $this->handleMissingTranslationKeys;
        $this->handleMissingTranslationKeys = false;

        $line = parent::get($key, [], $locale, $fallback);

        $this->handleMissingTranslationKeys = $handleMissingTranslationKeys;

        $resolvedLocale = $locale ?: $this->locale;

        if (! is_null($this->loaded['*']['*'][$resolvedLocale][$key] ?? null)) {
            return true;
        }

        return $line !== $key;
    }
}
