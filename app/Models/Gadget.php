<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** OpenPNE 3 `gadget`. */
class Gadget extends Model
{
    use StoresTimesInUtc;

    protected $fillable = ['context', 'zone', 'name', 'source_type', 'sort_order'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    /** @return HasMany<GadgetConfig, $this> */
    public function configs(): HasMany
    {
        return $this->hasMany(GadgetConfig::class);
    }

    /** The last of a name, as the site takes it: nothing in the table keeps a name to one row. */
    public function config(string $name): ?string
    {
        return $this->configs->where('name', $name)->last()?->value;
    }
}
