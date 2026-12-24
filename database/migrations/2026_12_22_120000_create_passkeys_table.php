<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Passkeys of kit users, with the columns laravel/passkeys expects.
 *
 * Skipped when the app already published that package's own migration.
 * `user_id` is a uuid like every other kit foreign key onto `users`.
 */
return new class extends Migration
{
    /** Its name marks the table as the kit's own; see down(). */
    private const CREDENTIAL_INDEX = 'sk_passkeys_credential_id_unique';

    public function up(): void
    {
        if (Schema::hasTable('passkeys')) {
            return;
        }

        Schema::create('passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->string('name');
            // Base64url of the 1023 bytes WebAuthn allows.
            $credentialId = $table->string('credential_id', 1364)->unique(self::CREDENTIAL_INDEX);

            // Case-sensitive, and utf8mb4 would not fit the 3072-byte index limit.
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $credentialId->charset('ascii')->collation('ascii_bin');
            }

            $table->json('credential');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * An app-owned table stays: up() skipped it, and it holds sign-in keys.
     */
    public function down(): void
    {
        if (Schema::hasIndex('passkeys', self::CREDENTIAL_INDEX)) {
            Schema::dropIfExists('passkeys');
        }
    }
};
