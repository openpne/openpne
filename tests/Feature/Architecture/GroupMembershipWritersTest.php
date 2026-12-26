<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A membership starts with the talk read to its newest message; without the snapshot everything said before the
 * joining counts as unread (docs/internals/group-talk.md, "The cursor is snapshotted, not defaulted"). TalkReadCursorSnapshotTest runs each path, and
 * a new one is added to both.
 */
class GroupMembershipWritersTest extends TestCase
{
    public function test_every_writer_of_a_membership_snapshots_the_read_cursor(): void
    {
        // Without spaces, so that a chain broken over lines is the same chain.
        $writes = "/->(members|groupMemberships)\\(\\)->\\w*(create|insert|save|attach|sync)\\w*\\(|table\\('group_members'\\)->\\w*(insert|upsert)\\w*\\(|\\bGroupMember::(query\\(\\)->)?\\w*(create|insert|upsert)\\w*\\(|newGroupMember\\b/i";

        $found = [];
        foreach ((new Finder)->files()->in(app_path())->exclude('Upgrade')->name('*.php') as $file) {
            if (preg_match($writes, (string) preg_replace('/\s+/', '', $file->getContents())) !== 1) {
                continue;
            }
            $path = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            $found[] = $path;
            $this->assertStringContainsString('TalkReadCursor::snapshot(', $file->getContents(), "{$path} adds a member without the read cursor");
        }
        sort($found);

        $this->assertSame([
            'app/Features/Group/Actions/AddAllMembers.php',
            'app/Features/Group/Actions/ApproveMember.php',
            'app/Features/Group/Actions/CreateGroup.php',
            'app/Features/Group/Actions/JoinDefaultGroups.php',
            'app/Features/Group/Actions/JoinGroup.php',
            'app/Features/TalkImport/Actions/LinkImportedAuthor.php',
            'app/Features/TalkImport/Actions/OpenImport.php',
        ], $found);
    }
}
