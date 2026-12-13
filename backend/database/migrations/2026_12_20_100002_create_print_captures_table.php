<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Printing: the options of one printer as a PC reported them (job print_capture, read only). */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('print_captures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->string('printer_name', 200);
            $table->uuid('job_id')->nullable()->index();
            $table->string('status', 16)->default('pending'); // pending | done | failed
            $table->string('message', 500)->nullable();
            $table->string('driver', 200)->nullable();
            $table->json('capabilities')->nullable();
            $table->json('current')->nullable();
            $table->uuid('print_ticket_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::table('print_device_states', function (Blueprint $table) {
            $table->string('settings_status', 32)->nullable();
            $table->string('settings_message', 500)->nullable();
        });

        Schema::table('print_device_syncs', function (Blueprint $table) {
            $table->string('default_printer_status', 32)->nullable();
            $table->string('default_printer_message', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('print_device_syncs', function (Blueprint $table) {
            $table->dropColumn(['default_printer_status', 'default_printer_message']);
        });
        Schema::table('print_device_states', function (Blueprint $table) {
            $table->dropColumn(['settings_status', 'settings_message']);
        });
        Schema::dropIfExists('print_captures');
    }
};
