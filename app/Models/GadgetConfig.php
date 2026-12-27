<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GadgetConfig extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    protected $fillable = ['gadget_id', 'name', 'value'];

    /** @return BelongsTo<Gadget, $this> */
    public function gadget(): BelongsTo
    {
        return $this->belongsTo(Gadget::class);
    }
}
