<?php

namespace App\Database;

/** PostgreSQL connection that binds dates in the default (organization) time zone: see NormalizesDateBindings. */
class PostgresConnection extends \Illuminate\Database\PostgresConnection
{
    use NormalizesDateBindings;
}
