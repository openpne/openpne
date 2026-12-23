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
 * @property int $last_used_at Unix seconds
 * @property int|null $unmailed_at Unix seconds of a sign-in no mail has told the member of yet
 * @property string|null $unmailed_device
 */
class KnownBrowser extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $fillable = ['member_id', 'token_hash', 'last_used_at', 'unmailed_at', 'unmailed_device'];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'last_used_at' => 'integer',
            'unmailed_at' => 'integer',
        ];
    }

    /** @return Builder<KnownBrowser> */
    public function prunable(): Builder
    {
        return static::where('last_used_at', '<=', KnownBrowsers::expiredAt());
    }
}
