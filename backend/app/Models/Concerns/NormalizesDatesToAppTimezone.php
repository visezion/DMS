<?php

namespace App\Models\Concerns;

use Carbon\Carbon;

/**
 * Laravel stores datetimes as wall-clock strings without a zone. Carbon instances that carry another
 * zone (for example parsed "...Z" timestamps from an agent) would otherwise be written as UTC wall
 * time and read back as application-timezone wall time, shifting the instant. This trait converts
 * every DateTimeInterface into the application timezone before it is serialised for storage.
 */
trait NormalizesDatesToAppTimezone
{
    public function fromDateTime($value)
    {
        if ($value instanceof \DateTimeInterface) {
            $value = Carbon::instance($value)->setTimezone((string) config('app.timezone', 'UTC'));
        }

        return parent::fromDateTime($value);
    }
}
