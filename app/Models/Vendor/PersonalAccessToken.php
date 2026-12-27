<?php

declare(strict_types=1);

namespace App\Models\Vendor;

use App\Models\Concerns\StoresTimesInUtc;
use Laravel\Sanctum\PersonalAccessToken as BasePersonalAccessToken;

class PersonalAccessToken extends BasePersonalAccessToken
{
    use StoresTimesInUtc;

    protected $table = 'personal_access_tokens';
}
