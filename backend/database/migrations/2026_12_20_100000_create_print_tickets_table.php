<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Printing: Windows PrintTicket XML documents (uploaded or read from a PC) used as the base of a printer's settings. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('print_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 80);
            $table->string('source', 16); // upload | captured
            $table->uuid('source_device_id')->nullable()->index();
            $table->string('source_printer', 200)->nullable();
            $table->longText('xml');
            $table->char('sha256', 64);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_tickets');
    }
};
