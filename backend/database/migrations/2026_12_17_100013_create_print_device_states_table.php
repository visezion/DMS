<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Printing: last status the agent reported for each printer on each device. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('print_device_states', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->uuid('printer_id')->nullable()->index();
            $table->string('local_name', 64);
            $table->string('status', 32);
            $table->string('message', 500)->nullable();
            $table->timestamp('observed_at')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'local_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_device_states');
    }
};
