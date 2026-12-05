<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Laravel's standard database-notifications table, for the admin topbar bell.
 *
 * Skipped when the app already has one (`php artisan notifications:table`).
 * The notifiable morph is a string pair rather than `morphs()` because kit
 * users have UUID keys — same call as the activity_log morph widening.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notifications')) {
            return;
        }

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->string('notifiable_id');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['notifiable_type', 'notifiable_id']);
        });
    }

    /**
     * Intentionally empty: up() may have skipped an app-owned table, and
     * rolling back must never drop that one.
     */
    public function down(): void {}
};
