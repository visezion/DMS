<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Priority between DMS policies: when two policies on one PC set the same registry value differently, the higher priority wins
 * (agent PolicyPrecedence). 50 for every existing policy keeps today's behaviour (equal priorities are reported as conflicts).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('policies', 'priority')) {
            Schema::table('policies', function (Blueprint $table) {
                $table->unsignedSmallInteger('priority')->default(50);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('policies', 'priority')) {
            Schema::table('policies', function (Blueprint $table) {
                $table->dropColumn('priority');
            });
        }
    }
};
