<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Settings imported from Administrative Templates: which template (source "admx:<file>") and its category path. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gpo_catalog_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('gpo_catalog_entries', 'source')) {
                $table->string('source', 120)->nullable()->index();
            }
            if (! Schema::hasColumn('gpo_catalog_entries', 'category')) {
                $table->string('category', 300)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('gpo_catalog_entries', function (Blueprint $table) {
            foreach (['source', 'category'] as $column) {
                if (Schema::hasColumn('gpo_catalog_entries', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
