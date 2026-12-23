<?php

namespace App\Models;

use App\Auth\KnownBrowsers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A browser a member has signed in from, one row for each member who has
 * (docs/internals/sessions.md, "Known browsers").
 *
 * @property int $id
 * @property int $member_id
 * @property string $token_hash
 * @property string $login_key
 * @property int $last_used_at Unix seconds
 */
class KnownBrowser extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $fillable = ['member_id', 'token_hash', 'login_key', 'last_used_at'];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'last_used_at' => 'integer',
        ];
    }

    /** @return Builder<KnownBrowser> */
    public function prunable(): Builder
    {
        return static::where('last_used_at', '<=', KnownBrowsers::expiredAt());
    }
}
