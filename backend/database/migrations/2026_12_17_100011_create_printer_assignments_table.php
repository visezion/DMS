<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Printing: a printer is wanted on a device or on every device of a group. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('printer_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('printer_id')->index();
            $table->string('target_type', 16); // device | group
            $table->uuid('target_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['printer_id', 'target_type', 'target_id'], 'printer_assignments_unique_target');
            $table->index(['target_type', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('printer_assignments');
    }
};
