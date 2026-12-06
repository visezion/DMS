<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Group Policy settings an organisation adds to the editor's list itself (label, registry value, allowed values). */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('gpo_catalog_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('label', 160);
            $table->string('help', 500)->nullable();
            $table->string('class', 8); // MACHINE | USER
            $table->string('keyname', 512);
            $table->string('valuename', 255);
            $table->string('type', 16); // REG_SZ | REG_EXPAND_SZ | REG_DWORD | REG_QWORD
            $table->json('options')->nullable(); // value => label
            $table->unsignedBigInteger('range_min')->nullable();
            $table->unsignedBigInteger('range_max')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'class', 'valuename']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gpo_catalog_entries');
    }
};
