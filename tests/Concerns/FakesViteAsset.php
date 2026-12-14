<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Vite;
use Illuminate\Foundation\ViteException;
use Illuminate\Support\Facades\Vite as ViteFacade;
use Illuminate\Support\HtmlString;

/** `withoutVite()` keeps the real `asset()`, which reads the build's manifest that a test run may not have. */
trait FakesViteAsset
{
    private function fakeViteAsset(bool $missing = false): void
    {
        ViteFacade::clearResolvedInstance();
        $this->swap(Vite::class, new class($missing) extends Vite
        {
            public function __construct(private readonly bool $missing) {}

            public function __invoke($entrypoints, $buildDirectory = null)
            {
                return new HtmlString('');
            }

            public function asset($asset, $buildDirectory = null)
            {
                return $this->missing ? throw new ViteException("Unable to locate file in Vite manifest: {$asset}.") : '/vite-fake/'.$asset;
            }
        });
    }
}
