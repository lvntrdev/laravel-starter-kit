<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Saved table views, and the view each user opens a table with.
 *
 * The `sk_` prefix keeps clear of tables the app may own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sk_datatable_views', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id');
            $table->string('table_key', 100);
            $table->string('name', 60);
            // sha256 of the lowercased name: collations disagree on what counts as the same name.
            $table->char('name_hash', 64);
            $table->json('payload');
            $table->boolean('is_shared')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'table_key', 'name_hash'], 'sk_dv_user_table_name_unique');
            $table->index(['table_key', 'is_shared'], 'sk_dv_table_shared_idx');

            $table->foreign('user_id', 'sk_dv_user_foreign')
                ->references('id')->on('users')
                ->cascadeOnDelete()
                ->restrictOnUpdate();
        });

        Schema::create('sk_datatable_view_defaults', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id');
            $table->string('table_key', 100);
            $table->foreignId('view_id');

            $table->unique(['user_id', 'table_key'], 'sk_dvd_user_table_unique');

            $table->foreign('user_id', 'sk_dvd_user_foreign')
                ->references('id')->on('users')
                ->cascadeOnDelete()
                ->restrictOnUpdate();
            $table->foreign('view_id', 'sk_dvd_view_foreign')
                ->references('id')->on('sk_datatable_views')
                ->cascadeOnDelete()
                ->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sk_datatable_view_defaults');
        Schema::dropIfExists('sk_datatable_views');
    }
};
