<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use Composer\InstalledVersions;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * `replace` in composer.json keeps out a package that a dependency requires and OpenPNE never reaches.
 * Composer then no longer says when something starts to need it, so this does. A site that wants the
 * package takes its line out of `replace`, and here its test and its name in the last one.
 */
class LeftOutPackagesTest extends TestCase
{
    /** Filament's Excel export is the only code that calls it. */
    public function test_openspout_is_left_out_and_only_the_export_of_filament_names_it(): void
    {
        $this->assertSame(['filament/actions'], $this->packagesRequiring('openspout/openspout'));

        $actions = InstalledVersions::getInstallPath('filament/actions').'/src';
        $naming = [];
        foreach (Finder::create()->files()->in($actions)->name('*.php')->contains('OpenSpout\\') as $file) {
            $naming[] = strtok($file->getRelativePathname(), '/');
        }
        $this->assertSame(['Exports'], array_values(array_unique($naming)));

        $exporting = Finder::create()->files()->in(app_path())->name('*.php')->contains('/\bExport(Bulk)?Action\b|Actions\\\\Exports\b|\bOpenSpout\b/');
        $this->assertSame([], array_keys(iterator_to_array($exporting)));
    }

    /** Passport's own `passport:keys` is the only code that calls it, and App\Console\Commands\PassportKeysCommand stands in its place. */
    public function test_phpseclib_is_left_out_and_only_the_key_command_of_passport_names_it(): void
    {
        $this->assertSame(['laravel/passport'], $this->packagesRequiring('phpseclib/phpseclib'));

        $passport = InstalledVersions::getInstallPath('laravel/passport').'/src';
        $naming = Finder::create()->files()->in($passport)->name('*.php')->contains('/\bphpseclib\d*\\\\/');
        $this->assertSame(['Console/KeysCommand.php'], array_values(array_map(fn ($file): string => $file->getRelativePathname(), iterator_to_array($naming))));

        $own = Finder::create()->files()->in(app_path())->name('*.php')->contains('/\bphpseclib\d*\\\\/');
        $this->assertSame([], array_keys(iterator_to_array($own)));
    }

    public function test_every_package_left_out_has_a_test_here(): void
    {
        $this->assertSame(['openspout/openspout', 'phpseclib/phpseclib'], array_keys($this->composerFile('composer.json')['replace']));
    }

    /** @return list<string> */
    private function packagesRequiring(string $name): array
    {
        $lock = $this->composerFile('composer.lock');
        $requiring = array_filter([...$lock['packages'], ...$lock['packages-dev']], fn (array $package): bool => isset($package['require'][$name]));

        return array_values(array_column($requiring, 'name'));
    }

    /** @return array<string, mixed> */
    private function composerFile(string $file): array
    {
        return json_decode((string) file_get_contents(base_path($file)), true, flags: JSON_THROW_ON_ERROR);
    }
}
