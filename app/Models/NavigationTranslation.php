<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The OpenPNE 3 Doctrine I18n shape: the key is (id, lang) and `id` is not an autoincrement, so a
 * write is an upsert.
 */
class NavigationTranslation extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    public $incrementing = false;

    protected $fillable = ['id', 'caption', 'lang'];

    /** @return BelongsTo<Navigation, $this> */
    public function navigation(): BelongsTo
    {
        return $this->belongsTo(Navigation::class, 'id', 'id');
    }
}
