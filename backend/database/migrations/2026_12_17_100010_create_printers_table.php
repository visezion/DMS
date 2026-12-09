<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Printing: one row per printer DMS deploys (kind ipp | smb | tcpip). See docs/strategy/PRINTING.md. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('printers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 64);
            $table->string('kind', 16); // ipp | smb | tcpip
            $table->uuid('connector_instance_id')->nullable()->index();
            $table->string('queue_name', 80)->nullable();
            $table->string('ipp_url', 400)->nullable();
            $table->string('host', 253)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('protocol', 8)->nullable(); // raw | lpr
            $table->string('lpr_queue', 80)->nullable();
            $table->string('driver_name', 200)->nullable();
            $table->uuid('driver_package_version_id')->nullable()->index();
            $table->string('location', 255)->nullable();
            $table->string('comment', 500)->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('printers');
    }
};
