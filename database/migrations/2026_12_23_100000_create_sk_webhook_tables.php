<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Outgoing webhooks: the addresses, and one row per event sent to each of them.
 *
 * The `sk_` prefix keeps clear of `webhook_*` tables the app may own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sk_webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('url', 2048);
            // Ciphertext of the kit's data-encryption key, never the plain secret.
            $table->text('secret');
            $table->json('events');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('sk_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            // Sent as `webhook-id`; a retry keeps it, so the receiver can drop duplicates.
            $table->uuid('uuid');
            $table->unsignedBigInteger('endpoint_id');
            $table->string('event', 100);
            // The exact text that is sent: the signature covers it byte for byte.
            $table->longText('payload');
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            // Goes up with every manual retry, so a job of an older run can be told apart.
            $table->unsignedInteger('run')->default(0);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->text('response_excerpt')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamps();

            $table->unique('uuid', 'sk_wd_uuid_unique');
            $table->index(['endpoint_id', 'created_at'], 'sk_wd_endpoint_created_idx');
            $table->index(['status', 'created_at'], 'sk_wd_status_created_idx');
            $table->index('created_at', 'sk_wd_created_idx');

            $table->foreign('endpoint_id', 'sk_wd_endpoint_foreign')
                ->references('id')->on('sk_webhook_endpoints')
                ->cascadeOnDelete()
                ->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sk_webhook_deliveries');
        Schema::dropIfExists('sk_webhook_endpoints');
    }
};
