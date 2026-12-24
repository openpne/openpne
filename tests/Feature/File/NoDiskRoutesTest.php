<?php

namespace Tests\Feature\File;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Every file goes out through a route of the app that asks the policy, so no disk may have routes of its own. */
class NoDiskRoutesTest extends TestCase
{
    public function test_no_disk_is_served_by_the_framework(): void
    {
        $names = collect(Route::getRoutes()->getRoutesByName())->keys();

        $this->assertSame([], $names->filter(fn (string $name): bool => Str::startsWith($name, 'storage.'))->values()->all());
    }
}
