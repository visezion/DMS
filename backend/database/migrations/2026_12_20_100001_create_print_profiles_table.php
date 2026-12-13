<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Printing: print profiles. A profile holds printers with their settings, a default printer and the PaperCut client choice, and is
 * assigned to groups and PCs (print_profile_assignments). Several profiles on one PC: assigned to the PC itself first, then the
 * higher priority, then the name (docs/strategy/PRINTING.md, "Print profiles").
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('print_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 80);
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('priority')->default(50);
            $table->boolean('enabled')->default(true);
            $table->uuid('default_printer_id')->nullable()->index();
            $table->string('default_printer_mode', 16)->default('none'); // none | set_once | always
            $table->string('papercut_mode', 16)->default('inherit'); // inherit | on | off
            $table->json('papercut_server')->nullable(); // {server-name, server-ip, server-port}
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('print_profile_printers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('profile_id')->index();
            $table->uuid('printer_id')->index();
            $table->json('settings')->nullable();
            $table->uuid('print_ticket_id')->nullable()->index();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['profile_id', 'printer_id']);
        });

        Schema::create('print_profile_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('profile_id')->index();
            $table->string('target_type', 16); // device | group
            $table->uuid('target_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['profile_id', 'target_type', 'target_id'], 'print_profile_assignments_unique_target');
            $table->index(['target_type', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_profile_assignments');
        Schema::dropIfExists('print_profile_printers');
        Schema::dropIfExists('print_profiles');
    }
};
