<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One call for one destination.
 *
 * @property int $id
 * @property int $attempts
 * @property Carbon|null $delivered_at
 * @property Carbon|null $given_up_at
 * @property string|null $result
 */
class AiCallDelivery extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    protected $fillable = ['ai_call_id', 'ai_call_destination_id', 'attempts', 'delivered_at', 'given_up_at', 'result'];

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'delivered_at' => 'datetime', 'given_up_at' => 'datetime'];
    }

    /** @return BelongsTo<AiCall, $this> */
    public function call(): BelongsTo
    {
        return $this->belongsTo(AiCall::class, 'ai_call_id');
    }

    /** @return BelongsTo<AiCallDestination, $this> */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(AiCallDestination::class, 'ai_call_destination_id');
    }
}
