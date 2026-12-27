<?php

namespace Tests\Feature\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * A literal order in app/ by a time, or by the place someone gave a row, is followed, before the call
 * that executes or caps it, by a unique-key tiebreak (docs/internals/ordering.md, "Guards"). Queries that
 * order by a variable, orders assembled across statements, and rows sorted after they were read are outside
 * its sight and rely on their SQL pins.
 */
class TimeOrderTiebreakTest extends TestCase
{
    /** Two rows may have the same value in each: OpenPNE 3 gave many items one place, or none. */
    private const COLUMNS = 'created_at|updated_at|sort_at|bumped_at|last_comment_time|published_at|open_date|latest_message_at|latest_at|last_said|window_start|ym|sort_order|number|position';

    /** A primary key, bare or table-qualified, is the one tiebreak unique on any table; `min(id)` is its aggregate over a group. */
    private const PRIMARY_KEY = '/->(?:orderBy|orderByDesc)\([\'"](?:[a-z_]+\.)?id[\'"]|->orderByRaw\(\'min\(id\)\'\)/';

    /**
     * Tails that are unique only in one query, by file: a pivot's other key column, the union's
     * `(role, row_id)`, the conversation heads' counterpart after a shared latest message. Not by line:
     * a site that changed the file, by as little as an import, would then have to change this one too.
     *
     * A list where the file has several, in their order in it.
     *
     * @var array<string, string|list<string>>
     */
    private const COMPOSITE_TAILS = [
        'app/Features/Friend/Queries/ListFriends.php' => '/->orderByPivot\(\'friend_id\'/',
        'app/Features/Member/Queries/NamedMembers.php' => '/->orderByDesc\(\'friendships\.friend_id\'\)/',
        'app/Features/Friend/Queries/ListPendingRequests.php' => ['/->orderByPivot\(\'target_id\'/', '/->orderByPivot\(\'requester_id\'/'],
        'app/Features/Block/Queries/ListBlocks.php' => '/->orderByPivot\(\'blocked_id\'/',
        'app/Features/Group/Queries/ListPendingMembers.php' => '/->orderByPivot\(\'member_id\'/',
        'app/Features/DirectMessage/Queries/ListDirectMessages.php' => '/->orderByDesc\(\'role\'\)->orderByDesc\(\'row_id\'\)/',
        'app/Features/DirectMessage/Queries/ShowDirectMessage.php' => '/->orderBy\(\'role\',[^)]*\)\s*->orderBy\(\'row_id\'/',
        'app/Features/PasswordHelp/PasswordHelpers.php' => ['/->orderBy\(\'helper_id\'\)/', '/->orderBy\(\'member_id\'\)/'],
        'app/Features/DirectMessage/Queries/ConversationList.php' => '/->orderByDesc\(\'heads\.counterpart_id\'\)/',
    ];

    /** @var array<string, array{string, string}> the column, or latest(), whose order needs no tiebreak there, with the reason, by file */
    private const UNIQUE_ON_ITS_OWN = [
        'app/Models/Member.php' => ['latest', 'the order the framework gives the relation, which a reader that lists rows replaces'],
        'app/Features/Diary/Queries/MemberDiaryMonthlyCounts.php' => ['ym', 'ym is the group key'],
        'app/Console/Commands/PublishHomeIssueCommand.php' => ['window_start', 'windows do not overlap (windowIsClear), so one issue per window_start'],
        'app/Console/Commands/RebuildHomeIssuesCommand.php' => ['window_start', 'windows do not overlap (windowIsClear), so one issue per window_start'],
        'app/Models/Poll.php' => ['number', 'unique within a poll'],
        'app/Admin/Items/ItemsScreen.php' => ['sort_order', 'the next statement adds the id'],
    ];

    public function test_every_literal_time_order_ends_on_a_unique_key(): void
    {
        $root = base_path();
        $time = '(?:[a-z_]+\.)?(?:'.self::COLUMNS.')';
        $pattern = '/(?:->|::)(?:orderBy|orderByDesc|orderByPivot|reorder)\([\'"]'.$time.'[\'"]|(?:->|::)orderByRaw\((?:\'[^\']*\b'.$time.'\b[^\']*\'|"[^"]*\b'.$time.'\b[^"]*")|(?:->|::)(?:latest|oldest)\((?:\)|[\'"]'.$time.'[\'"]\))/';
        $matches = 0;
        $untied = [];
        $unused = [...array_keys(self::COMPOSITE_TAILS), ...array_keys(self::UNIQUE_ON_ITS_OWN)];

        foreach ($this->phpFilesUnder($root.'/app') as $path) {
            $relative = substr($path, strlen($root) + 1);
            $source = file_get_contents($path);
            $nth = 0;

            foreach ($this->statementsMatching($pattern, $source) as [$line, $order, $chain]) {
                $matches++;
                if (preg_match(self::PRIMARY_KEY, $chain) === 1) {
                    continue;
                }
                if ($this->isAllowed($relative, $nth++, $order, $chain)) {
                    $unused = array_values(array_diff($unused, [$relative]));

                    continue;
                }
                $untied[] = "{$relative}:{$line}";
            }
        }

        $this->assertGreaterThan(20, $matches, 'the pattern found too few orders to be looking at the right code');
        $this->assertSame([], $untied);
        // An allowance nothing used any more is a licence waiting for the wrong query.
        $this->assertSame([], $unused);
    }

    private function isAllowed(string $file, int $nth, string $order, string $chain): bool
    {
        $tails = self::COMPOSITE_TAILS[$file] ?? [];
        $tail = is_array($tails) ? ($tails[$nth] ?? null) : $tails;
        [$column] = self::UNIQUE_ON_ITS_OWN[$file] ?? [null];

        return ($column !== null && preg_match("/\b{$column}\b/", $order) === 1)
            || ($tail !== null && preg_match($tail, $chain) === 1);
    }

    /**
     * The chain runs from the order to the call that executes or caps it, so a tiebreak on another
     * arm of the same statement does not count for this one.
     *
     * @return list<array{int, string, string}> the line, the order and what follows it
     */
    private function statementsMatching(string $pattern, string $source): array
    {
        preg_match_all($pattern, $source, $found, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($found[0] as [$text, $offset]) {
            $rest = substr($source, $offset + strlen($text));
            preg_match('/;|->(?:paginate|simplePaginate|cursorPaginate|get|first|firstOrFail|sole|pluck|limit|take|count|exists|chunk|lazy|cursor|value|toBase)\(/', $rest, $terminal, PREG_OFFSET_CAPTURE);
            $chain = $terminal === [] ? $rest : substr($rest, 0, $terminal[0][1]);
            $out[] = [substr_count(substr($source, 0, $offset), "\n") + 1, $text, $chain];
        }

        return $out;
    }

    /** @return list<string> */
    private function phpFilesUnder(string $dir): array
    {
        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
