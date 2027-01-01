<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A queue worker and a web server in worker mode serve many people in one process, and a static property is still there
 * for the next of them (docs/internals/worker-mode.md). So each is known here, by what it holds.
 */
class StaticPropertiesTest extends TestCase
{
    /** All of them the same for everybody. What belongs to one request goes into a scoped service. */
    private const KNOWN = [
        'Database/StoredTime.php' => ['zone'],
        'Gadgets/GadgetKindRegistry.php' => ['byName'],
        'Mail/Template/MailTemplateDefaults.php' => ['cache'],
        'Support/BootCaches.php' => ['before'],
        'Support/ClassicThemes.php' => ['themes'],
        'Support/CommonPasswordList.php' => ['path', 'set'],
        'Support/MarkdownText.php' => ['converters', 'htmlSanitizer', 'sanitizers'],
        'Support/MarkdownUrlLinker.php' => ['asciiUrlRegex'],
        // Keyed by the request or the dispatcher itself, and gone with it.
        'Support/ReadOnlySite.php' => ['told'],
        'Support/ToldOfCreated.php' => ['listening'],
        'Support/UrlRangeTextParser.php' => ['regex'],
    ];

    public function test_what_outlives_a_request_is_known(): void
    {
        $found = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            // The place of a screen in the menu, written in its class and nowhere else.
            $names = array_values(array_diff(self::staticsIn($file->getContents()), ['navigationSort']));
            if ($names !== []) {
                $found[str_replace('\\', '/', $file->getRelativePathname())] = $names;
            }
        }
        ksort($found);

        $this->assertSame(self::KNOWN, $found);
    }

    public function test_every_way_to_write_one_is_seen(): void
    {
        $this->assertSame(['a', 'b', 'c', 'd'], self::staticsIn('<?php class A { private static ?B $a = null; static public array $b; protected static $c; static function x(C $no) { static $d = 1; self::$no = static fn ($no) => 1; return new static($no); } }'));
    }

    /** @return list<string> */
    private static function staticsIn(string $code): array
    {
        $names = [];
        $tokens = array_values(array_filter(token_get_all($code), static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($tokens as $i => $token) {
            if (! is_array($token) || $token[0] !== T_STATIC) {
                continue;
            }
            // What may stand between `static` and the name: another word of the declaration, or a type.
            for ($next = $i + 1; isset($tokens[$next]); $next++) {
                $one = $tokens[$next];
                if (is_array($one) && $one[0] === T_VARIABLE) {
                    $names[] = substr($one[1], 1);
                    break;
                }
                $type = is_array($one) ? in_array($one[0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STRING, T_ARRAY, T_CALLABLE, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) : in_array($one, ['?', '|'], true);
                if (! $type) {
                    break;
                }
            }
        }
        sort($names);

        return $names;
    }
}
