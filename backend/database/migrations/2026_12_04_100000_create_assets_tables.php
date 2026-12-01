<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Asset register, its append-only history and software licences (docs/strategy/ASSETS_AND_HELPDESK.md). */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('asset_tag', 64)->unique();
            $table->string('name', 190)->nullable();
            $table->string('kind', 32)->default('computer')->index();
            $table->uuid('device_id')->nullable()->unique();
            $table->string('manufacturer', 190)->nullable();
            $table->string('model', 190)->nullable();
            $table->string('serial_number', 190)->nullable()->index();
            $table->string('status', 24)->default('in_stock')->index();
            $table->string('condition', 24)->nullable();
            $table->uuid('assigned_directory_user_id')->nullable()->index();
            $table->string('assigned_label', 190)->nullable();
            $table->string('site', 120)->nullable();
            $table->string('building', 120)->nullable();
            $table->string('room', 120)->nullable();
            $table->string('supplier', 190)->nullable();
            $table->date('purchase_date')->nullable();
            $table->decimal('purchase_cost', 12, 2)->nullable();
            $table->string('currency', 8)->nullable();
            $table->string('invoice_ref', 120)->nullable();
            $table->date('warranty_end')->nullable()->index();
            $table->string('warranty_provider', 190)->nullable();
            $table->json('specs')->nullable();
            $table->json('manual_overrides')->nullable();
            $table->timestamp('last_inventory_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->string('disposal_method', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('asset_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('asset_id')->index();
            $table->string('type', 32)->index();
            $table->string('summary', 500);
            $table->json('details')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_label', 190)->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('software_licenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 190);
            $table->string('publisher', 190)->nullable();
            $table->string('match_pattern', 190);
            $table->unsignedInteger('seats')->default(0);
            $table->text('license_key')->nullable();
            $table->date('expires_at')->nullable()->index();
            $table->string('supplier', 190)->nullable();
            $table->decimal('cost', 12, 2)->nullable();
            $table->string('invoice_ref', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('software_licenses');
        Schema::dropIfExists('asset_events');
        Schema::dropIfExists('assets');
    }
};
