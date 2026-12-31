<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Middleware\SetLocale;
use App\Services\TermService;
use Tests\TestCase;

/**
 * Pins the term key set to match across locales: the admin form renders one row per name, and a
 * name missing from one locale would be hidden or fall back silently.
 */
class TermDefaultsConsistencyTest extends TestCase
{
    public function test_every_supported_locale_defines_the_same_term_names(): void
    {
        $reference = array_keys(TermService::defaults(SetLocale::SUPPORTED_LOCALES[0]));
        sort($reference);

        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            $keys = array_keys(TermService::defaults($locale));
            sort($keys);

            $this->assertSame(
                $reference,
                $keys,
                "lang/{$locale}/terms.php must define the same term names as lang/".SetLocale::SUPPORTED_LOCALES[0].'/terms.php',
            );
        }
    }

    /** The overrides of a site that came from OpenPNE 3 are stored under these names; a renamed one is lost there without a migration. */
    public function test_the_term_names_of_openpne3_are_kept(): void
    {
        $this->assertSame([], array_diff(
            ['nickname', 'friend', 'my_friend', 'community', 'activity', 'post_activity'],
            array_keys(TermService::defaults('ja')),
        ));
    }

    public function test_default_values_are_non_empty_strings(): void
    {
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            foreach (TermService::defaults($locale) as $name => $value) {
                $this->assertIsString($value, "lang/{$locale}/terms.php['{$name}'] must be a string");
                $this->assertNotSame('', $value, "lang/{$locale}/terms.php['{$name}'] must not be empty");
            }
        }
    }
}
