<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * A page where one member sets a new password, printed by openpne:member:password-page.
 *
 * @property int $member_id
 * @property string $token_hash
 * @property Carbon $created_at
 */
class PasswordPage extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    public const HOURS = 24;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'member_id';

    protected $fillable = ['member_id', 'token_hash', 'created_at'];

    protected $casts = ['member_id' => 'integer', 'created_at' => 'datetime'];

    /** @return Builder<PasswordPage> */
    public static function usable(#[SensitiveParameter] string $raw): Builder
    {
        return static::where('token_hash', hash('sha256', $raw))->where('created_at', '>', now()->subHours(self::HOURS));
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return Builder<PasswordPage> */
    public function prunable(): Builder
    {
        return static::where('created_at', '<=', now()->subHours(self::HOURS));
    }
}
