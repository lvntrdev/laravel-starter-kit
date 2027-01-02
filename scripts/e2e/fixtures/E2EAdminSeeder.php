<?php

namespace Database\Seeders;

use App\Enums\RoleEnum;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Passkeys\Passkey;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use RuntimeException;

/**
 * Disposable fixture seeder for the Playwright E2E smoke suite.
 *
 * NOT part of the shipped consumer scaffold (`stubs/`) and NOT wired into
 * `DatabaseSeeder`. It is invoked directly by the E2E test harness against a
 * throwaway SQLite fixture database only.
 *
 * The email/password below are fixed TEST-ONLY defaults, overridable via
 * env. They exist solely to let the smoke test log in against a disposable
 * fixture database and must never be used against a real/production
 * database.
 */
class E2EAdminSeeder extends Seeder
{
    /**
     * Create (or find) the E2E users: admins with the system_admin role, and one
     * viewer who may only read users.
     *
     * Idempotent: safe to run repeatedly against the same fixture — users are
     * looked up by email, and the role assignment is synced rather than
     * appended.
     */
    public function run(): void
    {
        $password = env('E2E_ADMIN_PASSWORD', 'e2e-test-password-only');

        $admin = $this->seedAdmin(env('E2E_ADMIN_EMAIL', 'e2e-admin@example.test'), 'Admin', $password);

        // The expired-password spec can age this account without affecting other sign-ins.
        $this->seedAdmin('e2e-expired-password@example.test', 'ExpiredPassword', $password);

        // two-factor.spec.ts turns 2FA on for its user; a separate account keeps
        // a challenge from ever landing in front of the smoke spec's login.
        $this->seedAdmin('e2e-2fa@example.test', 'TwoFactor', $password);

        // passkeys.spec.ts starts from an account without passkeys. Not
        // $user->passkeys(): an upgraded app keeps its own User model, which
        // may not have the relation.
        $passkeyUser = $this->seedAdmin('e2e-passkey@example.test', 'Passkey', $password);
        Passkey::query()->where('user_id', $passkeyUser->getKey())->delete();

        // datatable-editing.spec.ts: this user may see the Users table, but not share a view of it.
        $viewer = $this->seedUser('e2e-viewer@example.test', 'Viewer', $password, RoleEnum::User);
        $viewer->syncPermissions(['users.read']);

        // The same spec leaves a default view behind when it fails, and that
        // would open the Users table filtered in every spec after it.
        DB::table('sk_datatable_views')->whereIn('user_id', [$admin->getKey(), $viewer->getKey()])->delete();

        // Fresh installs ship with 2FA and passkeys switched off; the specs need them on.
        $settings = app(SettingService::class);
        $settings->setValue('auth.two_factor', '1');
        $settings->setValue('auth.passkeys', '1');

        // The specs share one account and sign in more often than the three times
        // a minute it is allowed. This leaves the relaxed limit (30 per IP).
        $settings->setValue('auth.login_throttle', '0');

        // Dummy keys: enough to start a Google sign-in, never to finish one.
        // Without laravel/socialite (the upgrade fixture) they have no effect.
        $settings->setValue('social_login.google_enabled', '1');
        $settings->setValue('social_login.google_client_id', 'e2e-dummy-client-id');
        $settings->setValue('social_login.google_client_secret', 'e2e-dummy-client-secret');

        // failed-jobs.spec.ts retries the first one; a "sync" job can never be retried.
        $this->seedFailedJob('e2e00000-0000-4000-8000-000000000001', 'database', 'E2E retryable job');
        $this->seedFailedJob('e2e00000-0000-4000-8000-000000000002', 'sync', 'E2E sync job');
    }

    /** Puts the row back as it was, so the seeder can run before every attempt of a spec. */
    private function seedFailedJob(string $uuid, string $connection, string $name): void
    {
        $failer = app('queue.failer');
        $failer->forget($uuid);

        // The payload Laravel's queue writes, under a name of its own for the screen.
        $failer->log($connection, 'default', json_encode([
            'uuid' => $uuid,
            'displayName' => $name,
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'maxTries' => 1,
            'maxExceptions' => null,
            'failOnTimeout' => false,
            'backoff' => null,
            'timeout' => null,
            'retryUntil' => null,
            'data' => [
                'commandName' => E2EHarmlessJob::class,
                'command' => serialize(new E2EHarmlessJob),
            ],
        ], JSON_THROW_ON_ERROR), new RuntimeException("{$name}: the service did not answer."));
    }

    private function seedAdmin(string $email, string $lastName, string $password): User
    {
        return $this->seedUser($email, $lastName, $password, RoleEnum::SystemAdmin);
    }

    private function seedUser(string $email, string $lastName, string $password, RoleEnum $role): User
    {
        $user = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'first_name' => 'E2E',
                'last_name' => $lastName,
                'email_verified_at' => now(),
                'password' => Hash::make($password),
                'status' => 'active',
            ]
        );

        // Keep credentials in sync with env on reruns (fixture DB may be reused),
        // and start with 2FA off — a failed two-factor.spec.ts run leaves it on.
        $user->forceFill([
            'password' => Hash::make($password),
            'status' => 'active',
            'email_verified_at' => $user->email_verified_at ?? now(),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        $user->syncRoles($role->value);

        return $user;
    }
}
