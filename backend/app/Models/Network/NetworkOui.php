<?php

namespace App\Models\Network;

use Illuminate\Database\Eloquent\Model;

/** One IEEE OUI prefix (first 3 bytes of a MAC, six upper-case hex digits) and its vendor. Imported by an administrator; not bundled. */
class NetworkOui extends Model
{
    protected $table = 'network_oui';
    protected $primaryKey = 'prefix';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];
}
