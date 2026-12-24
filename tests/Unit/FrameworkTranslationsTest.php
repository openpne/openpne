<?php

declare(strict_types=1);

namespace Tests\Unit;

use Composer\InstalledVersions;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The messages of Laravel in lang/ are kept by hand, so a key that a new Laravel adds has to be noticed here. */
class FrameworkTranslationsTest extends TestCase
{
    #[TestWith(['ja'])]
    #[TestWith(['en'])]
    public function test_every_message_of_laravel_has_ours(string $locale): void
    {
        $files = glob(InstalledVersions::getInstallPath('laravel/framework').'/src/Illuminate/Translation/lang/en/*.php') ?: [];
        $this->assertNotSame([], $files);

        $missing = [];
        foreach ($files as $file) {
            // `custom` and `attributes` are examples for the app to replace.
            $theirs = Arr::dot(Arr::except(require $file, ['custom', 'attributes']));
            $path = dirname(__DIR__, 2)."/lang/{$locale}/".basename($file);
            $ours = is_file($path) ? Arr::dot(require $path) : [];
            foreach (array_keys($theirs) as $key) {
                if (! is_string($ours[$key] ?? null) || trim($ours[$key]) === '') {
                    $missing[] = basename($file, '.php').'.'.$key;
                }
            }
        }

        $this->assertSame([], $missing);
    }
}
