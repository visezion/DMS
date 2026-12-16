<?php

namespace App\Database;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Dates are stored as wall-clock times without a zone and read back in PHP's default time zone, which is the organization's
 * time zone once it is set (AppServiceProvider). A query value in another zone (a "->utc()" instant) was written as its own
 * wall-clock time, so on a server set to Europe/Athens a class booked for 23:34 was compared as 21:34 local. Every date bound
 * to a query is therefore converted to the default zone first: the same instant, written the way it is read.
 */
trait NormalizesDateBindings
{
    public function prepareBindings(array $bindings)
    {
        $zone = date_default_timezone_get();
        foreach ($bindings as $key => $value) {
            if ($value instanceof DateTimeInterface && $value->getTimezone()->getName() !== $zone) {
                $bindings[$key] = DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone($zone));
            }
        }

        return parent::prepareBindings($bindings);
    }
}
