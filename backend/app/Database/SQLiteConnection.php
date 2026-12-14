<?php

namespace App\Database;

/** SQLite connection that binds dates in the default (organization) time zone: see NormalizesDateBindings. */
class SQLiteConnection extends \Illuminate\Database\SQLiteConnection
{
    use NormalizesDateBindings;
}
