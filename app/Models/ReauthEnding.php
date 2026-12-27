<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A login that ended by logout or by another login in the same browser, kept until that login's
 * absolute lifetime and the longest grant have both run out (docs/internals/security.md, "Grants").
 *
 * @property string $login_key
 * @property int $member_id
 * @property int $expires_at Unix seconds
 */
class ReauthEnding extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    protected $primaryKey = 'login_key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['login_key', 'member_id', 'expires_at'];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'expires_at' => 'integer',
        ];
    }

    /** @return Builder<ReauthEnding> */
    public function prunable(): Builder
    {
        return static::where('expires_at', '<=', now()->getTimestamp());
    }
}
