<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imaging (golden images): the files DMS stores (images, boot environment files, driver packs), received in resumable chunks
 * and hashed by the server, and the library built on them.
 */
return new class extends Migration {
    public function up(): void
    {
        // One stored file. It is written in chunks (status uploading), then hashed in the background (hashing), then ready.
        Schema::create('imaging_files', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('kind', 24); // image | boot_wim | boot_sdi | driver_pack
            $table->string('origin', 16); // upload | registered | capture
            $table->string('file_name', 160);
            $table->string('storage_path', 400)->nullable();
            $table->unsignedBigInteger('expected_bytes')->default(0);
            $table->unsignedBigInteger('received_bytes')->default(0);
            $table->string('client_fingerprint', 64)->nullable(); // sha256 of size, name and the first MiB, to resume with the same file
            $table->string('status', 16)->default('uploading'); // uploading | hashing | ready | failed
            $table->string('error', 500)->nullable();
            $table->string('sha256', 64)->nullable();
            $table->unsignedInteger('chunk_size')->nullable();
            $table->json('chunk_hashes')->nullable(); // sha256 per chunk, so a download can resume and verify chunk by chunk
            $table->json('metadata')->nullable(); // what the server read from the file (WIM images, boot signer, driver count)
            $table->timestamp('hashed_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->uuid('captured_from_device_id')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });

        Schema::create('golden_images', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 120);
            $table->string('description', 1000)->nullable();
            $table->string('architecture', 8)->default('amd64');
            $table->string('status', 16)->default('active'); // active | archived
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('golden_image_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('golden_image_id')->index();
            $table->unsignedInteger('version');
            $table->uuid('file_id')->index();
            $table->unsignedInteger('wim_index')->default(1);
            $table->string('wim_image_name', 200)->nullable();
            $table->string('edition_id', 80)->nullable();
            $table->string('os_build', 40)->nullable();
            $table->unsignedBigInteger('expanded_bytes')->nullable(); // TOTALBYTES of the WIM image: the space it needs once applied
            $table->string('generalized', 8)->default('unknown'); // yes | no | unknown
            $table->string('generalized_source', 16)->nullable(); // inspected | capture | attested
            $table->boolean('contains_agent')->nullable();
            $table->string('boot_signer', 16)->default('unknown'); // pca2011 | uefi2023 | both | unknown
            $table->string('status', 16)->default('draft'); // draft | approved | retired
            $table->unsignedSmallInteger('pilot_required')->default(1);
            $table->unsignedSmallInteger('pilot_succeeded')->default(0);
            $table->string('notes', 2000)->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['golden_image_id', 'version']);
        });

        // A customer-built WinPE (boot.wim + boot.sdi from their own ADK). One is active per architecture.
        Schema::create('boot_environments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('label', 120);
            $table->string('architecture', 8)->default('amd64');
            $table->uuid('wim_file_id');
            $table->uuid('sdi_file_id');
            $table->string('adk_version', 40)->nullable();
            $table->string('boot_signer', 16)->default('unknown');
            $table->json('drivers')->nullable(); // storage and network drivers added to the WinPE (names), for the preflight
            $table->string('status', 16)->default('draft'); // draft | active | retired
            $table->string('notes', 2000)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        // Drivers injected offline after an image is applied, for PCs that match manufacturer + model (+ SKU).
        Schema::create('driver_packs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('label', 120);
            $table->string('manufacturer', 120);
            $table->string('model', 160);
            $table->string('sku', 80)->nullable();
            $table->string('architecture', 8)->default('amd64');
            $table->uuid('file_id');
            $table->string('status', 16)->default('active'); // active | retired
            $table->string('notes', 2000)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['manufacturer', 'model']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_packs');
        Schema::dropIfExists('boot_environments');
        Schema::dropIfExists('golden_image_versions');
        Schema::dropIfExists('golden_images');
        Schema::dropIfExists('imaging_files');
    }
};
