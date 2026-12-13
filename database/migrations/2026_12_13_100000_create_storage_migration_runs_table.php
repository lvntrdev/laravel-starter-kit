<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Run log for storage-provider migrations and verify passes.
 *
 * One row per run: progress counters, the resume cursor, the capped
 * problem-row report, the "one active run at a time" lock (status) and a
 * hash of where the disks pointed at begin (disk_fingerprint). Disk names
 * are as wide as media.disk.
 * `started_by_user_id` is a soft reference on purpose — no FK — so the
 * audit row survives the user being deleted. Additive create only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_migration_runs', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 16);
            $table->string('from_disk')->nullable();
            $table->string('to_disk');
            $table->char('disk_fingerprint', 64)->nullable();
            $table->string('status', 24)->default('pending')->index('idx_smr_status');
            $table->unsignedBigInteger('cursor_media_id')->nullable();
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('processed')->default(0);
            $table->unsignedInteger('migrated')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('missing')->default(0);
            $table->unsignedInteger('mismatched')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('remaining_on_source')->nullable();
            $table->json('report')->nullable();
            $table->text('error')->nullable();
            $table->char('started_by_user_id', 36)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_migration_runs');
    }
};
