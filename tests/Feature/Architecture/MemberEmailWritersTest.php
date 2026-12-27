<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Nothing in the admin panel changes a member's address, or removing their second factors there would
 * open the account to the administrator (docs/internals/security.md, "Lockout recovery").
 */
class MemberEmailWritersTest extends TestCase
{
    public function test_an_address_is_replaced_only_by_the_members_own_confirmation_and_the_command_line(): void
    {
        $this->assertSame([
            'app/Features/Member/Actions/ConfirmEmailChange.php',
            'app/Features/Member/Actions/ForceChangeMemberEmail.php',
            'app/Features/Member/Actions/ReplaceMemberEmail.php',
        ], $this->filesNaming('ReplaceMemberEmail'));

        $this->assertSame([
            'app/Console/Commands/ChangeMemberEmailCommand.php',
            'app/Features/Member/Actions/ForceChangeMemberEmail.php',
        ], $this->filesNaming('ForceChangeMemberEmail'));

        // The second only names it in what it prints.
        $this->assertSame(['app/Console/Commands/ChangeMemberEmailCommand.php', 'app/Console/Commands/MemberPasswordPageCommand.php'], $this->filesNaming('openpne:member:change-email', except: 'app/Upgrade/'));
    }

    /** @return list<string> */
    private function filesNaming(string $name, ?string $except = null): array
    {
        $found = [];
        $root = base_path('app');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = 'app/'.substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() === 'php' && ($except === null || ! str_starts_with($path, $except))
                && str_contains((string) file_get_contents($file->getPathname()), $name)) {
                $found[] = $path;
            }
        }
        sort($found);

        return $found;
    }
}
