<?php

declare(strict_types=1);

namespace App\Database;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/** For a connection: every DateTime handed to a query as a value is compared and stored in UTC ({@see StoredTime}). */
trait BindsTimesInUtc
{
    public function prepareBindings(array $bindings)
    {
        foreach ($bindings as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $bindings[$key] = CarbonImmutable::instance($value)->setTimezone(StoredTime::zone());
            }
        }

        return parent::prepareBindings($bindings);
    }
}
