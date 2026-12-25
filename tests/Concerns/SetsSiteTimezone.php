<?php

declare(strict_types=1);

namespace Tests\Concerns;

/** For a test that names clock times: the zone they are in, for that test alone. */
trait SetsSiteTimezone
{
    protected function siteIn(string $zone): void
    {
        $before = date_default_timezone_get();
        date_default_timezone_set($zone);
        config(['app.timezone' => $zone]);
        $this->beforeApplicationDestroyed(static fn () => date_default_timezone_set($before));
    }
}
