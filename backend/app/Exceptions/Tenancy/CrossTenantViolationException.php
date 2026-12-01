<?php

namespace App\Exceptions\Tenancy;

use RuntimeException;

/** A write would put a row into another organisation or attach it to another organisation's row. */
class CrossTenantViolationException extends RuntimeException
{
}
