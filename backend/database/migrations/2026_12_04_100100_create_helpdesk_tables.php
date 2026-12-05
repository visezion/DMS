<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ITSM-lite helpdesk: tickets, comments, history, attachments, SLA targets and knowledge base. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->unsignedBigInteger('number')->unique();
            $table->string('type', 16)->default('incident')->index();
            $table->string('priority', 16)->default('medium')->index();
            $table->string('status', 16)->default('new')->index();
            $table->string('subject', 255);
            $table->text('description')->nullable();
            $table->string('category', 120)->nullable();
            $table->string('source', 24)->default('admin')->index();
            $table->string('source_key', 190)->nullable()->index();
            $table->unsignedInteger('occurrences')->default(1);
            $table->uuid('requester_directory_user_id')->nullable()->index();
            $table->string('requester_name', 190)->nullable();
            $table->string('requester_email', 255)->nullable();
            $table->unsignedBigInteger('assignee_user_id')->nullable()->index();
            $table->string('team', 120)->nullable()->index();
            $table->uuid('device_id')->nullable()->index();
            $table->uuid('asset_id')->nullable()->index();
            $table->uuid('approval_request_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('response_due_at')->nullable();
            $table->timestamp('resolve_due_at')->nullable()->index();
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('resolved_at')->nullable()->index();
            $table->timestamp('closed_at')->nullable();
            $table->boolean('response_breached')->default(false)->index();
            $table->boolean('resolve_breached')->default(false)->index();
            $table->timestamps();
        });

        Schema::create('ticket_comments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('ticket_id')->index();
            $table->unsignedBigInteger('author_user_id')->nullable();
            $table->string('author_label', 190)->nullable();
            $table->string('visibility', 12)->default('internal');
            $table->text('body');
            $table->boolean('ai_draft')->default(false);
            $table->timestamps();
        });

        Schema::create('ticket_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('ticket_id')->index();
            $table->string('type', 32)->index();
            $table->string('summary', 500);
            $table->json('details')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_label', 190)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('ticket_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('ticket_id')->index();
            $table->string('original_name', 255);
            $table->string('stored_name', 190);
            $table->string('mime', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
        });

        Schema::create('sla_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('priority', 16);
            $table->unsignedInteger('response_minutes')->nullable();
            $table->unsignedInteger('resolve_minutes')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'priority']);
        });

        Schema::create('kb_articles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('title', 190);
            $table->string('slug', 200)->unique();
            $table->string('category', 120)->nullable();
            $table->longText('body_markdown');
            $table->string('status', 12)->default('draft')->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('ticket_kb_articles', function (Blueprint $table) {
            $table->uuid('ticket_id');
            $table->uuid('kb_article_id');
            $table->timestamp('created_at')->nullable();
            $table->primary(['ticket_id', 'kb_article_id']);
        });
    }

    public function down(): void
    {
        foreach (['ticket_kb_articles', 'kb_articles', 'sla_policies', 'ticket_attachments', 'ticket_events', 'ticket_comments', 'tickets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
