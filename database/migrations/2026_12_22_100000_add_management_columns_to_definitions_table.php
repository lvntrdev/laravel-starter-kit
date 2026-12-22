<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Columns behind Settings > Definitions.
     *
     * is_system     — rows the code relies on. The TRUE default is the point:
     *                 every row that exists today came from a seeder, and so does
     *                 every row an app's older seeder will still insert. Both
     *                 start locked without a backfill; only the panel writes
     *                 false. A NULL is read as "system" too.
     * customized_at — when the panel last edited a system row. Re-seeding leaves
     *                 the label, severity and icon of such a row alone.
     */
    public function up(): void
    {
        Schema::table('definitions', function (Blueprint $table) {
            $table->boolean('is_system')->nullable()->default(true)->after('visibility');
            $table->timestamp('customized_at')->nullable()->after('is_system');
        });
    }

    public function down(): void
    {
        Schema::table('definitions', function (Blueprint $table) {
            $table->dropColumn(['is_system', 'customized_at']);
        });
    }
};
