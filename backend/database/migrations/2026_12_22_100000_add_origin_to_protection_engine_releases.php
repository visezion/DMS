<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where an engine release came from: upload (dashboard upload), registered (a file already in storage) or server_build (built by
 * this server from the engine source it ships with). NULL = registered before this column existed. Only server builds are replaced
 * by newer server builds on their own; a package somebody uploaded stays active until a person changes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('protection_engine_releases', function (Blueprint $table) {
            if (! Schema::hasColumn('protection_engine_releases', 'origin')) {
                $table->string('origin', 20)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('protection_engine_releases', function (Blueprint $table) {
            if (Schema::hasColumn('protection_engine_releases', 'origin')) {
                $table->dropColumn('origin');
            }
        });
    }
};
