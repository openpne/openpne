<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $member_id
 * @property string $code_hash SHA-256, as the code is 80 random bits
 * @property Carbon $created_at
 */
class PasswordCode extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'member_id';

    protected $fillable = ['member_id', 'code_hash', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];
}
