<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which DMS code-signing certificate signed an agent build (SHA-1 thumbprint, a public value). NULL = unsigned. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_releases', function (Blueprint $table) {
            if (! Schema::hasColumn('agent_releases', 'signed_thumbprint')) {
                $table->string('signed_thumbprint', 40)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('agent_releases', function (Blueprint $table) {
            if (Schema::hasColumn('agent_releases', 'signed_thumbprint')) {
                $table->dropColumn('signed_thumbprint');
            }
        });
    }
};
