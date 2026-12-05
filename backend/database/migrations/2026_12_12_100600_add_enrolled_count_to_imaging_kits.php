<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** USB kits count every PC they enrolled across all downloads of their configuration, so max_uses is a real limit. */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('imaging_kits', 'enrolled_count')) {
            Schema::table('imaging_kits', function (Blueprint $table) {
                $table->unsignedInteger('enrolled_count')->default(0)->after('max_uses');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('imaging_kits', 'enrolled_count')) {
            Schema::table('imaging_kits', function (Blueprint $table) {
                $table->dropColumn('enrolled_count');
            });
        }
    }
};
