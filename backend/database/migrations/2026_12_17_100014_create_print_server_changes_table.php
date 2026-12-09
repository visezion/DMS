<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Printing: history of queue changes DMS made on a print server (import, create_queue, remove_queue). Never holds a secret. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('print_server_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('connector_instance_id')->index();
            $table->string('action', 16); // import | create_queue | remove_queue
            $table->string('queue_name', 80)->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('status', 8); // ok | failed
            $table->text('error')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_server_changes');
    }
};
