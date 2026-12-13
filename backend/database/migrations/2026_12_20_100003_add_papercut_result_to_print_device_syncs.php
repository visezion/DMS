<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Printing: what the PC last reported about the PaperCut client settings (configured, unchanged, removed, not_managed, not_installed, failed). */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('print_device_syncs', function (Blueprint $table) {
            $table->string('papercut_status', 16)->nullable();
            $table->string('papercut_message', 500)->nullable();
            $table->timestamp('papercut_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('print_device_syncs', function (Blueprint $table) {
            $table->dropColumn(['papercut_status', 'papercut_message', 'papercut_at']);
        });
    }
};
