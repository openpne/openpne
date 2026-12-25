<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Casts\CivilDate;
use App\Database\BindsTimesInUtc;
use App\Database\StoredTime;
use DateTimeInterface;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * Every date attribute of the model is an instant: the row holds it in UTC, and the model hands it out
 * on the site's clock (docs/internals/runtime.md, "Site timezone"). Every model needs this, since
 * {@see BindsTimesInUtc} converts what its queries compare with. A column naming a day and no instant
 * takes the {@see CivilDate} cast instead.
 */
trait StoresTimesInUtc
{
    /**
     * A string without an offset is a value read from the row, never something a person typed: what is
     * assigned to an attribute arrives at {@see fromDateTime()}.
     */
    protected function asDateTime($value)
    {
        if (! is_string($value) || is_numeric($value)) {
            return parent::asDateTime($value);
        }

        try {
            $stored = Date::createFromFormat($this->getDateFormat(), $value, StoredTime::zone());
        } catch (InvalidArgumentException) {
            $stored = false;
        }

        return ($stored ?: Date::parse($value, StoredTime::zone()))->setTimezone(date_default_timezone_get());
    }

    /** A string without an offset is on the site's clock here. */
    public function fromDateTime($value)
    {
        if (empty($value)) {
            return $value;
        }

        $at = match (true) {
            // The base class reads an object's wall clock again, which names two instants in an hour that comes twice.
            $value instanceof DateTimeInterface => Date::instance($value),
            is_string($value) => parent::asDateTime($value),
            default => $this->asDateTime($value),
        };

        return $at->copy()->setTimezone(StoredTime::zone())->format($this->getDateFormat());
    }

    /** The base class compares by {@see fromDateTime()}, which reads both rows' strings on the site's clock, where two instants can share one reading. */
    public function originalIsEquivalent($key)
    {
        $value = $this->attributes[$key] ?? null;
        $original = $this->original[$key] ?? null;

        if (is_string($value) && is_string($original) && $this->isDateAttribute($key)) {
            return $this->asDateTime($value)->equalTo($this->asDateTime($original));
        }

        return parent::originalIsEquivalent($key);
    }
}
