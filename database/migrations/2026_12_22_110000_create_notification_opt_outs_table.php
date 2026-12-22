<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Notification channels a user switched off in their profile.
 *
 * A row means "do not send"; no row means the notification decides, so a new
 * notification type reaches everyone without a backfill. The notifiable is a
 * string pair for the same reason as in the notifications table: kit users have
 * UUID keys. Column widths keep the unique index within MySQL's key limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_opt_outs', function (Blueprint $table) {
            $table->id();
            $table->string('notifiable_type', 150);
            $table->string('notifiable_id', 64);
            $table->string('type', 100);
            $table->string('channel', 50);
            $table->timestamp('created_at')->nullable();

            $table->unique(['notifiable_type', 'notifiable_id', 'type', 'channel'], 'notification_opt_outs_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_opt_outs');
    }
};
