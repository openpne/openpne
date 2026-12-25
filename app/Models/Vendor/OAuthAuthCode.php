<?php

declare(strict_types=1);

namespace App\Models\Vendor;

use App\Models\Concerns\StoresTimesInUtc;
use Laravel\Passport\AuthCode;

class OAuthAuthCode extends AuthCode
{
    use StoresTimesInUtc;
}
