<?php

namespace Lvntr\StarterKit\Registrars;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Lvntr\StarterKit\Domain\Backup\Jobs\RunBackupJob;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Domain\Logs\Events\LogFilesDeleted;
use Lvntr\StarterKit\Domain\Logs\Listeners\LogActivityForLogFilesDeleted;
use Lvntr\StarterKit\Domain\Notification\Listeners\ApplyNotificationPreferences;
use Lvntr\StarterKit\Domain\Role\Events\RoleCreated;
use Lvntr\StarterKit\Domain\Role\Events\RoleDeleted;
use Lvntr\StarterKit\Domain\Role\Events\RoleUpdated;
use Lvntr\StarterKit\Domain\Role\Listeners\LogRoleCreated;
use Lvntr\StarterKit\Domain\Role\Listeners\LogRoleDeleted;
use Lvntr\StarterKit\Domain\Role\Listeners\LogRoleUpdated;
use Lvntr\StarterKit\Domain\SocialLogin\Listeners\LinkPendingSocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\PendingSocialIdentity;
use Lvntr\StarterKit\Domain\SocialLogin\SocialTwoFactorChallenge;
use Lvntr\StarterKit\Domain\User\Actions\RevokeUserAccessAction;
use Lvntr\StarterKit\Domain\User\Events\UserCreated;
use Lvntr\StarterKit\Domain\User\Events\UserDeleted;
use Lvntr\StarterKit\Domain\User\Events\UserUpdated;
use Lvntr\StarterKit\Domain\User\Listeners\LogPasskeyChange;
use Lvntr\StarterKit\Domain\User\Listeners\LogUserCreated;
use Lvntr\StarterKit\Domain\User\Listeners\LogUserDeleted;
use Lvntr\StarterKit\Domain\User\Listeners\LogUserUpdated;
use Lvntr\StarterKit\Domain\User\Listeners\RevokeCredentialsOnPasswordChange;
use Lvntr\StarterKit\Domain\User\Listeners\RevokeCredentialsOnPasswordReset;
use Lvntr\StarterKit\Domain\Webhook\KitWebhookEvents;
use Lvntr\StarterKit\Domain\Webhook\WebhookEventRegistry;
use Lvntr\StarterKit\Support\ContentLocales;
use Lvntr\StarterKit\Support\PersonalDataMasker;
use Spatie\Activitylog\Actions\LogActivityAction;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\Models\Activity;

/** @internal */
final class KitEventRegistrar
{
    private static bool $activityCallbackRegistered = false;

    /**
     * Register vendor-resident domain event listeners.
     *
     * Only listeners whose BOTH event and listener live in vendor
     * (`Lvntr\StarterKit\Domain\*`) belong here — the registration key and the
     * dispatched object's `get_class()` are then the same vendor string, so the
     * dispatcher's string-keyed lookup matches.
     *
     * Why this is NOT in the consumer's DomainServiceProvider for the Logs
     * domain: the Logs event+listener were moved vendor-first, and
     * `DeleteLogFilesAction` (vendor) dispatches the VENDOR `LogFilesDeleted`.
     * On a fresh install the stub provider registered the listener under the
     * `App\Domain\Logs\Events\LogFilesDeleted::class` literal — a plain lexical
     * string that the class_alias never rewrites — so the dispatched vendor
     * object never matched and the audit listener silently never fired. Binding
     * here, with the vendor FQCN on both sides, is the fix.
     *
     * No double-fire risk (applies to every binding below):
     *   - Fresh install: only this vendor binding exists; vendor dispatch → 1 run.
     *     The stub DomainServiceProvider no longer registers these (the App-keyed
     *     Event::listen lines were removed when the domain moved vendor-first).
     *   - Existing consumer that kept its App\ event/listener+action: their
     *     App-keyed registration + App dispatch run once; this vendor binding is
     *     dormant (their App action never dispatches the vendor event).
     *   - Existing consumer reconciled to vendor (App copies removed): the alias
     *     makes the App import resolve to vendor, dispatch is the vendor object,
     *     and only this vendor binding matches — still exactly one run.
     *
     * Faz 6 — User and Role audit events (UserCreated/Updated/Deleted +
     * RoleCreated/Updated/Deleted) moved vendor-first alongside their Log*
     * listeners and their dispatching Create/Update/Delete actions. Their
     * registration moved here from the stub DomainServiceProvider for the SAME
     * reason as Logs: the vendor action dispatches the vendor event, and a stub
     * App-keyed `::class` literal would never match it.
     */
    public static function registerListeners(Container $app): void
    {
        Event::listen(
            LogFilesDeleted::class,
            LogActivityForLogFilesDeleted::class,
        );

        // ── User audit events (vendor event + vendor listener) ───────────────
        Event::listen(UserCreated::class, LogUserCreated::class);
        Event::listen(UserUpdated::class, LogUserUpdated::class);
        Event::listen(UserDeleted::class, LogUserDeleted::class);
        Event::listen([PasskeyRegistered::class, PasskeyDeleted::class], LogPasskeyChange::class);

        // ── Password reset → credential revocation ───────────────────────────
        // The FRAMEWORK event, not a Fortify hook: every reset path (Fortify's
        // web reset today, any API/console reset a consumer adds tomorrow)
        // converges on it, so the guarantee has exactly one door. Registered
        // unconditionally — Illuminate\Auth ships the event, so this costs a
        // dormant binding on an install that never resets a password and never
        // depends on Fortify or Passport being installed.
        Event::listen(PasswordReset::class, RevokeCredentialsOnPasswordReset::class);
        Event::listen(PasswordUpdatedViaController::class, RevokeCredentialsOnPasswordChange::class);

        // ── User deleted → credential revocation ─────────────────────────────
        // The model event, not DeleteUserAction: the bulk endpoint and any
        // consumer code delete the model directly. Matters for a SOFT-deleted
        // account — a later restore must not bring its old tokens back to life.
        Event::listen('eloquent.deleted: App\\Models\\User', static function (mixed $user): void {
            if ($user instanceof Authenticatable) {
                app(RevokeUserAccessAction::class)->executeForCredentialRotation(
                    $user,
                    RevokeUserAccessAction::TRIGGER_USER_DELETED,
                );

                self::rotateRememberToken($user);
            }
        });

        // ── Registration with a provider account ─────────────────────────────
        // Fortify fires Registered before it signs the new user in, so the
        // identity is used before the second listener drops it.
        Event::listen(TwoFactorAuthenticationChallenged::class, static function (TwoFactorAuthenticationChallenged $event): void {
            if (request()->hasSession()) {
                SocialTwoFactorChallenge::forget(request()->session());
                request()->session()->put('login.password_hash', self::passwordFingerprint($event->user));
            }
        });
        $app->afterResolving(TwoFactorLoginRequest::class, static function (TwoFactorLoginRequest $request): void {
            if ($request->hasSession()) {
                SocialTwoFactorChallenge::check($request->session());
                self::dropStaleTwoFactorLogin($request->session());
            }
        });
        Event::listen(Registered::class, LinkPendingSocialAccount::class);
        Event::listen(Login::class, static function (): void {
            if (request()->hasSession()) {
                PendingSocialIdentity::forget(request()->session());
                SocialTwoFactorChallenge::forget(request()->session());
                request()->session()->forget('login.password_hash');
            }
        });

        // ── Notification preferences ─────────────────────────────────────────
        // Laravel asks before every channel; false skips that channel only.
        Event::listen(NotificationSending::class, ApplyNotificationPreferences::class);

        // ── Impersonation → audit attribution ────────────────────────────────
        // Everything done while impersonating is recorded with the TARGET as
        // causer; name the operator on the row as well.
        // PreventDuringImpersonation fills the context.
        // Personal data is masked in the same hook.
        $activityModel = config('activitylog.activity_model');
        Event::listen(
            'eloquent.creating: '.(is_string($activityModel) ? $activityModel : Activity::class),
            self::prepareActivity(...),
        );

        // `activitylog.buffer.enabled` inserts rows in bulk, without a model event.
        // The callback list is static: register once per process, not per app.
        if (! self::$activityCallbackRegistered) {
            self::$activityCallbackRegistered = true;
            LogActivityAction::beforeLogging(static function (ActivityContract $activity): void {
                if ($activity instanceof Model) {
                    self::prepareActivity($activity);
                }
            });
        }

        // ── Content languages → locale cache ─────────────────────────────────
        Event::listen(
            ['eloquent.saved: App\\Models\\ContentLanguage', 'eloquent.deleted: App\\Models\\ContentLanguage'],
            // Not inline: a reader could re-cache the old rows before the commit.
            static fn () => DB::afterCommit(ContentLocales::flush(...)),
        );

        // ── Role audit events (vendor event + vendor listener) ───────────────
        Event::listen(RoleCreated::class, LogRoleCreated::class);
        Event::listen(RoleUpdated::class, LogRoleUpdated::class);
        Event::listen(RoleDeleted::class, LogRoleDeleted::class);

        // ── Failed backup → its cause ────────────────────────────────────────
        // By name: spatie/laravel-backup is optional.
        Event::listen(RunBackupJob::FAILURE_EVENT, RunBackupJob::recordFailure(...));

        // ── purge tasks in every app ─────────────────────────────────────────
        // sk:update keeps an edited routes/console.php, and without the tasks the
        // deliveries and export files (personal data) pile up. By now that file
        // has been read, so a line the app wrote itself wins.
        Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
            if (! str_starts_with((string) $event->command, 'schedule:')) {
                return;
            }

            $schedule = app(Schedule::class);

            $known = implode("\n", array_map(static fn ($task): string => (string) $task->command, $schedule->events()));

            foreach (['webhooks:purge' => 'daily', 'datatable:purge-exports' => 'hourly'] as $command => $frequency) {
                if (! str_contains($known, $command)) {
                    $schedule->command($command)->{$frequency}()->withoutOverlapping();
                }
            }
        });

        // ── schedule:run cron heartbeat ──────────────────────────────────────
        // Her `schedule:run` çağrısında (görev due olsun olmasın) bir timestamp
        // dosyası yazılır; sk:doctor ScheduleConfiguredCheck bununla cron'un
        // canlı olup olmadığını (dosya var mı / bayat mı) tespit eder. Yalnız
        // schedule:run komutunu dinler — string karşılaştırması, ihmal edilebilir
        // maliyet. Yazma en-iyi-çaba (@) — heartbeat başarısızlığı komutu bozmaz.
        Event::listen(CommandFinished::class, static function (CommandFinished $event): void {
            if ($event->command !== 'schedule:run') {
                return;
            }

            @file_put_contents(
                storage_path('framework/.schedule-last-run'),
                (string) time()
            );
        });
    }

    /**
     * In boot(), not while the registry is built: nothing resolves it until an
     * endpoint is edited, and the events have to be listened to before that. The
     * app's providers boot later, so an app registering the same key wins.
     */
    public static function registerWebhookEvents(Container $app): void
    {
        KitWebhookEvents::register($app->make(WebhookEventRegistry::class));
    }

    /**
     * A login that waits for its two-factor code ends when the password changes.
     * Without `login.id` Fortify refuses the code itself, before it reads it.
     */
    private static function dropStaleTwoFactorLogin(Session $session): void
    {
        if (! $session->has('login.id')) {
            return;
        }

        $user = Auth::guard(config('fortify.guard'))->getProvider()->retrieveById($session->get('login.id'));

        if ($user === null || ! hash_equals(self::passwordFingerprint($user), (string) $session->get('login.password_hash'))) {
            $session->forget(['login.id', 'login.remember', 'login.password_hash']);
        }
    }

    private static function passwordFingerprint(Authenticatable $user): string
    {
        return hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key'));
    }

    /**
     * A soft-deleted row keeps its remember token, so a restore would revive
     * every "remember me" cookie issued before the deletion.
     */
    private static function rotateRememberToken(Authenticatable $user): void
    {
        $column = $user->getRememberTokenName();

        if (! $user instanceof Model || ! $user->exists || $column === '') {
            return;
        }

        // Not loaded (a narrowed SELECT) is not the same as not there.
        if (! array_key_exists($column, $user->getAttributes())
            && ! $user->getConnection()->getSchemaBuilder()->hasColumn($user->getTable(), $column)) {
            return;
        }

        $user->newQueryWithoutScopes()->whereKey($user->getKey())->toBase()->update([$column => Str::random(60)]);
    }

    /**
     * Runs twice on an unbuffered row, so both steps must stay idempotent.
     */
    private static function prepareActivity(Model $activity): void
    {
        $operatorId = Context::get(ImpersonationSession::IMPERSONATOR_ID);

        if ($operatorId !== null && (string) $activity->getAttribute('causer_id') !== (string) $operatorId) {
            $activity->setAttribute('properties', collect($activity->getAttribute('properties'))
                ->put(ImpersonationSession::IMPERSONATOR_ID, $operatorId));
        }

        if (! PersonalDataMasker::enabled()) {
            return;
        }

        $activity->setAttribute('description', PersonalDataMasker::maskText((string) $activity->getAttribute('description')));

        foreach (['attribute_changes', 'properties'] as $column) {
            $payload = $activity->getAttribute($column);

            if ($payload !== null) {
                $activity->setAttribute($column, collect(PersonalDataMasker::maskArray(collect($payload)->all())));
            }
        }
    }
}
