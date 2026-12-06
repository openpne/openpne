<?php

declare(strict_types=1);

namespace Tests\Unit;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use PHPUnit\Framework\TestCase;

class LockedPhpFloorTest extends TestCase
{
    /** composer.json's config.platform.php sits above require.php so roave/security-advisories accepts it, which lets an update lock a package the published floor cannot run. */
    public function test_every_locked_runtime_package_runs_on_the_lowest_php_that_require_allows(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $lock = json_decode((string) file_get_contents($root.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $floor = preg_replace('/-dev$/', '', (new VersionParser)->parseConstraints($composer['require']['php'])->getLowerBound()->getVersion());

        $above = [];
        foreach ($lock['packages'] as $package) {
            $php = $package['require']['php'] ?? null;
            if ($php !== null && ! Semver::satisfies($floor, $php)) {
                $above[] = "{$package['name']} {$package['version']} requires php {$php}";
            }
        }

        $this->assertSame([], $above, "PHP {$floor} cannot install these locked packages");
    }
}
