<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Google, GitHub and Microsoft accounts linked to a user. No token is stored.
 *
 * The `sk_` prefix keeps clear of a `social_accounts` table the app may own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sk_social_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('provider', 32);
            // The provider's permanent id: opaque text, never interpreted.
            $providerUserId = $table->string('provider_user_id', 191);

            // The default collation would treat ids differing only in case as one account.
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $providerUserId->charset('utf8mb4')->collation('utf8mb4_bin');
            }

            // For display only; accounts are never matched by email.
            $table->string('email')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'provider'], 'sk_social_accounts_user_provider_unique');
            $table->unique(['provider', 'provider_user_id'], 'sk_social_accounts_identity_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sk_social_accounts');
    }
};
