<?php

declare(strict_types=1);

namespace App\Models\Vendor;

use App\Models\Concerns\StoresTimesInUtc;
use Laravel\Passport\DeviceCode;

class OAuthDeviceCode extends DeviceCode
{
    use StoresTimesInUtc;
}
