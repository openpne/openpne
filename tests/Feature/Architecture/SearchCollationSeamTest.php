<?php

namespace Tests\Feature\Architecture;

use App\Support\Database\SearchCollation;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Tests\TestCase;

/**
 * A LIKE outside SearchCollation compares through the column's collation, which is not what members
 * searching expect (docs/internals/text-comparison.md, "Search and name order"). Every string literal
 * in `app/` with the word in it is caught, so a raw fragment, an operator argument and English prose
 * alike have to be argued for here.
 */
class SearchCollationSeamTest extends TestCase
{
    /** @var array<string, array<string, string>> file => a piece of the literal => why it may say "like" */
    private const ALLOWED = [
        'app/Features/Notifications/ConsumeNotificationRows.php' => [
            "'like'" => 'digits in a JSON text the application wrote',
        ],
        'app/Console/Commands/ImageCacheCommand.php' => [
            "'like'" => 'a constant prefix of a MIME type, never member input',
        ],
        'app/Console/Commands/BackfillTimelineHashtagsCommand.php' => [
            'whereLike' => 'a constant mark, never member input',
            'orWhereLike' => 'a constant mark, never member input',
        ],
        'app/Admin/Files/FileList.php' => [
            "'like'" => 'a constant prefix of a MIME type, never member input',
            "'not like'" => 'a constant prefix of a MIME type, never member input',
        ],
        'app/Console/Commands/PruneOwnerlessFilesCommand.php' => [
            "NOT LIKE 'admin!_%'" => 'a constant prefix of a generated file name',
        ],
        'app/Upgrade/SourceLocale.php' => [
            "LIKE 'ja%'" => 'reads an OpenPNE 3 table, which keeps its own collation',
            "LIKE 'en%'" => 'reads an OpenPNE 3 table, which keeps its own collation',
        ],
        'app/Upgrade/Steps/CoreActivity.php' => [
            "LIKE '%/showActivity%'" => 'reads an OpenPNE 3 table, which keeps its own collation',
        ],
        'app/Upgrade/Steps/MemberUpgrade.php' => [
            "LIKE 'ja%'" => 'reads an OpenPNE 3 table, which keeps its own collation',
            "LIKE 'en%'" => 'reads an OpenPNE 3 table, which keeps its own collation',
        ],
        'app/Upgrade/Steps/MemberProfileUpgrade.php' => [
            " LIKE 'op_preset_%')))" => 'reads an OpenPNE 3 table, which keeps its own collation',
            "NOT LIKE 'op_preset_%')" => 'reads an OpenPNE 3 table, which keeps its own collation',
            "LIKE \\'op_preset_%%\\'" => 'reads an OpenPNE 3 table, which keeps its own collation',
            " NOT LIKE 'op_preset_%'\"" => 'reads an OpenPNE 3 table, which keeps its own collation',
        ],
        'app/Upgrade/Steps/NavigationUpgrade.php' => [
            "`uri` LIKE '/%'" => 'reads an OpenPNE 3 table, which keeps its own collation',
            "`uri` LIKE '@%'" => 'reads an OpenPNE 3 table, which keeps its own collation',
            "`uri` NOT LIKE '%?%'" => 'reads an OpenPNE 3 table, which keeps its own collation',
            " LIKE '%:id%' THEN REPLACE(" => 'a constant address of this step',
            " LIKE '%?%' THEN '&'" => 'a constant address of this step',
        ],
        'app/SiteCheck/SettingsCheck.php' => [
            'lower(email) like ?' => 'the end of a lowered address against a domain of .env, which has no wildcard',
        ],
        'app/Upgrade/Runner/ProfileAnswerPreflight.php' => [
            "`p`.`name` not like 'op_preset_%'" => 'reads an OpenPNE 3 table, which keeps its own collation',
        ],
        'app/Upgrade/Runner/ClassicThemeSelection.php' => [
            '`name` like ?' => 'reads an OpenPNE 3 table, which keeps its own collation',
        ],
    ];

    /** @var array<string, array<string, string>> file => a piece of English or a code that says "like" => what it is */
    private const PROSE = [
        'app/Upgrade/Runner/NicePreflight.php' => [
            'W-LIKE-' => 'a warning code naming opLikePlugin\'s likes',
            'like(s)' => 'prose in a warning',
            'a like lands' => 'prose in a warning',
        ],
        'app/Upgrade/Runner/FileBinMigration.php' => [
            'looks like this' => 'prose in an error',
        ],
        'app/Compat/Parities/MemberRouteParity.php' => [
            'worded like the' => 'prose in a parity note',
            'and like OpenPNE 3' => 'prose in a parity note',
        ],
        'app/Compat/Parities/DiaryRouteParity.php' => [
            'opLikePlugin' => 'the OpenPNE 3 plugin a parity source names',
            'like / cancel like' => 'prose in a parity element',
            'rather than the like alone' => 'prose in a parity note',
        ],
        'app/Compat/Parities/GroupEventRouteParity.php' => [
            'opLikePlugin' => 'the OpenPNE 3 plugin a parity source names',
            'like / cancel like' => 'prose in a parity element',
            'rather than the like alone' => 'prose in a parity note',
        ],
        'app/Compat/Parities/TimelineRouteParity.php' => [
            'opLikePlugin' => 'the OpenPNE 3 plugin a parity source names',
            'like / cancel like' => 'prose in a parity element',
            'rather than the like alone' => 'prose in a parity note',
        ],
        'app/Compat/Parities/GroupTopicRouteParity.php' => [
            'opLikePlugin' => 'the OpenPNE 3 plugin a parity source names',
            'like / cancel like' => 'prose in a parity element',
            'rather than the like alone' => 'prose in a parity note',
        ],
        'app/Features/Reactions/ReactionResponse.php' => [
            "'like-'" => 'the id prefix of the Classic box, after OpenPNE 3\'s like class',
        ],
    ];

    /** Laravel's own LIKE helpers, which compare through the column's collation. */
    private const LIKE_METHODS = ['wherelike', 'orwherelike', 'wherenotlike', 'orwherenotlike'];

    public function test_no_like_is_written_outside_the_helper(): void
    {
        $offending = [];
        foreach ($this->sources() as $path => $tokens) {
            foreach (self::likes($tokens) as [$line, $text]) {
                if (! self::allowed($path, $text)) {
                    $offending[] = "{$path}:{$line} {$text}";
                }
            }
        }

        $this->assertSame([], $offending, 'match a member-typed term through SearchCollation, or list the literal with its reason');
    }

    /** A SQL piece covering two literals would let a new LIKE in the same file pass as the listed one. */
    public function test_every_allowed_piece_is_still_written(): void
    {
        foreach ([[self::ALLOWED, true], [self::PROSE, false]] as [$list, $once]) {
            foreach ($list as $path => $pieces) {
                $texts = array_column(iterator_to_array(self::likes(token_get_all((string) file_get_contents(base_path($path)))), false), 1);
                foreach (array_keys($pieces) as $piece) {
                    $covered = count(array_filter($texts, fn (string $text): bool => str_contains($text, $piece)));
                    $this->assertTrue($once ? $covered === 1 : $covered > 0, "{$path}: {$piece} names {$covered} literals; drop it if none is left, lengthen it if it names more");
                }
            }
        }
    }

    private static function allowed(string $path, string $text): bool
    {
        foreach ([...array_keys(self::ALLOWED[$path] ?? []), ...array_keys(self::PROSE[$path] ?? [])] as $piece) {
            if (str_contains($text, $piece)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, mixed>  $tokens
     * @return iterable<array{int, string}> line and text of each literal or call that says "like"
     */
    private static function likes(array $tokens): iterable
    {
        foreach ($tokens as $token) {
            if (! is_array($token)) {
                continue;
            }
            [$id, $text, $line] = $token;
            $isLiteral = in_array($id, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                && preg_match('/\blike\b/i', $text) === 1;
            $isMethod = $id === T_STRING && in_array(strtolower($text), self::LIKE_METHODS, true);
            if ($isLiteral || $isMethod) {
                yield [$line, $text];
            }
        }
    }

    /** @return iterable<string, array<int, mixed>> */
    private function sources(): iterable
    {
        $helper = (string) (new ReflectionClass(SearchCollation::class))->getFileName();
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php' || $file->getPathname() === $helper) {
                continue;
            }
            yield substr($file->getPathname(), strlen(base_path()) + 1) => token_get_all((string) file_get_contents($file->getPathname()));
        }
    }
}
