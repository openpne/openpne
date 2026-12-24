<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use Composer\InstalledVersions;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * `replace` in composer.json keeps out a package that a dependency requires and OpenPNE never reaches.
 * Composer then no longer says when something starts to need it, so this does. A site that wants the
 * package takes its line out of `replace`, and its test here goes with it.
 */
class LeftOutPackagesTest extends TestCase
{
    /** Filament's Excel export is the only code that calls it. */
    public function test_openspout_is_left_out_and_only_the_export_of_filament_names_it(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['openspout/openspout'], array_keys($composer['replace']));

        $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true, flags: JSON_THROW_ON_ERROR);
        $requiring = array_filter([...$lock['packages'], ...$lock['packages-dev']], fn (array $package): bool => isset($package['require']['openspout/openspout']));
        $this->assertSame(['filament/actions'], array_values(array_column($requiring, 'name')));

        $actions = InstalledVersions::getInstallPath('filament/actions').'/src';
        $naming = [];
        foreach (Finder::create()->files()->in($actions)->name('*.php')->contains('OpenSpout\\') as $file) {
            $naming[] = strtok($file->getRelativePathname(), '/');
        }
        $this->assertSame(['Exports'], array_values(array_unique($naming)));

        $exporting = Finder::create()->files()->in(app_path())->name('*.php')->contains('/\bExport(Bulk)?Action\b|Actions\\\\Exports\b|\bOpenSpout\b/');
        $this->assertSame([], array_keys(iterator_to_array($exporting)));
    }
}
