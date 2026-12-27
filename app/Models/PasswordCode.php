<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $member_id
 * @property string $code_hash SHA-256, as the code is 80 random bits
 * @property Carbon $created_at
 * @property Carbon|null $expires_at set by a helper's reset, which it outlives only for the hold
 */
class PasswordCode extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'member_id';

    protected $fillable = ['member_id', 'code_hash', 'created_at', 'expires_at'];

    protected $casts = ['created_at' => 'datetime', 'expires_at' => 'datetime'];

    /**
     * @param  Builder<PasswordCode>  $query
     * @return Builder<PasswordCode>
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->where(static fn (Builder $code): Builder => $code->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
