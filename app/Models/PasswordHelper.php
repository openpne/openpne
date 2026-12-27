<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $member_id
 * @property int $helper_id
 * @property Carbon|null $accepted_at null while the helper has not agreed
 * @property Carbon $created_at
 */
class PasswordHelper extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    protected $fillable = ['member_id', 'helper_id', 'accepted_at', 'created_at'];

    protected $casts = ['member_id' => 'integer', 'helper_id' => 'integer', 'accepted_at' => 'datetime', 'created_at' => 'datetime'];

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function helper(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'helper_id');
    }
}
