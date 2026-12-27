<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Pins who reads the block table. A read of its own asks about two member ids and misses that a
 * block also covers the blocked member's AI accounts, so a new reader asks BlockLookup instead.
 */
class BlockTableReadersTest extends TestCase
{
    /** What names the table: itself, or the relations defined over it. */
    private const MARKERS = ['member_blocks', 'blocksMade', 'blocksReceived'];

    private const READERS = [
        // The rule, its bulk form, and the notification page's either-way form.
        'Features/Block/BlockLookup.php',
        'Support/ViewerRelations.php',
        'Features/Notifications/ReactionRowActors.php',
        // The member's own list and the two writes to it, which are about rows and not reach.
        'Features/Block/Actions/BlockMember.php',
        'Features/Block/Actions/UnblockMember.php',
        'Features/Block/Queries/ListBlocks.php',
        // The relation definitions themselves.
        'Models/Member.php',
        // Names each table with the columns that hold a time.
        'Database/InstantColumns.php',
        // Imports OpenPNE 3 rows, which name no AI account.
        'Upgrade/Steps/MemberBlockUpgrade.php',
    ];

    public function test_only_the_listed_files_read_the_block_table(): void
    {
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());
            if (array_filter(self::MARKERS, fn (string $marker): bool => str_contains($contents, $marker)) !== []) {
                $found[] = str_replace(app_path().'/', '', $file->getPathname());
            }
        }

        $this->assertEqualsCanonicalizing(self::READERS, $found, 'Ask App\Features\Block\BlockLookup rather than reading the block table.');
    }
}
