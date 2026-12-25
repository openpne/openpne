<?php

declare(strict_types=1);

namespace App\Database;

use Illuminate\Database\MariaDbConnection as BaseMariaDbConnection;

class MariaDbConnection extends BaseMariaDbConnection
{
    use BindsTimesInUtc;
}
