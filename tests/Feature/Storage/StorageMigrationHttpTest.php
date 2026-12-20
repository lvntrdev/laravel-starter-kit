<?php

use App\Models\Setting;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Lvntr\StarterKit\Domain\Storage\Jobs\RunStorageMigrationJob;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Http\Middleware\SecurityHeaders;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\PermissionServiceProvider;
use Spatie\Permission\Traits\HasRoles;

/*
|--------------------------------------------------------------------------
| Storage migration HTTP surface (I10 / I11)
|--------------------------------------------------------------------------
|
| The vendor module (src/routes/storage-migration.php) is driven through the
| real provider mount: web + auth + verified + the explicit
| check.permission:settings.update on every route. Feature/Storage is bound
| to DatabaseTestCase, which has no permission tables, so the Spatie provider
| is registered here and its own shipped migration builds them — the
| `settings.update` permission is SEEDED, otherwise the fail-closed
| "unmapped permission" branch would 403 everyone and every 403 assertion
| would pass for the wrong reason. Each 403 has a granted twin.
|
| Helpers / classes carry a `storageHttp` / `StorageHttp` prefix — Pest
| helpers and test classes are global for the process.
|
*/

if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

class StorageHttpUser extends AuthUser
{
    use HasRoles;

    protected $table = 'users';

    protected $guarded = [];

    protected string $guard_name = 'web';
}

const STORAGE_HTTP_PERMISSION_TABLES = ['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'];

function storageHttpUser(bool $granted = true): StorageHttpUser
{
    $user = StorageHttpUser::query()->create([
        'name' => 'Admin',
        'email' => uniqid('storage-http', true).'@example.test',
        'password' => 'x',
    ])->refresh();

    if ($granted) {
        $user->givePermissionTo('settings.update');
    }

    return $user;
}

function storageHttpRun(string $mode, string $status, array $attributes = []): StorageMigrationRun
{
    return StorageMigrationRun::query()->create(array_merge([
        'mode' => $mode,
        'from_disk' => $mode === StorageMigrationRun::MODE_MIGRATE ? 'local' : null,
        'to_disk' => 'r2',
        'status' => $status,
    ], $attributes));
}

function storageHttpMediaDiskSetting(): ?string
{
    return DB::table('settings')->where('group', 'storage')->where('key', 'media_disk')->value('value');
}

beforeEach(function (): void {
    $this->app->register(PermissionServiceProvider::class);
    config()->set('permission.teams', false);

    foreach (STORAGE_HTTP_PERMISSION_TABLES as $table) {
        Schema::dropIfExists($table);
    }

    (require dirname(__DIR__, 3).'/vendor/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub')->up();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('settings.update', 'web');
    CheckResourcePermission::flushCache();

    // Three kit disks, all plain local fakes (same visibility, writable).
    foreach (['local', 'r2', 'do'] as $disk) {
        config()->set("filesystems.disks.{$disk}", ['driver' => 'local', 'root' => storage_path("app/storage-http-{$disk}")]);
        Storage::fake($disk);
    }

    config()->set('queue.default', 'database');
    Queue::fake();

    // The media_disk flip is audited with the signed-in causer; the activity_log
    // table is not part of this harness.
    config()->set('activitylog.enabled', false);
});

afterEach(function (): void {
    foreach (STORAGE_HTTP_PERMISSION_TABLES as $table) {
        Schema::dropIfExists($table);
    }
});

it('mounts the three routes on a fresh install, each behind check.permission:settings.update', function (): void {
    foreach (['status' => 'GET', 'start' => 'POST', 'verify' => 'POST'] as $name => $method) {
        $route = app('router')->getRoutes()->getByName("settings.storage-migration.{$name}");

        expect($route)->not->toBeNull()
            ->and($route->methods())->toContain($method)
            ->and($route->uri())->toBe("settings/storage-migration/{$name}")
            ->and($route->gatherMiddleware())->toContain('web', 'auth', 'verified', 'check.permission:settings.update')
            ->and(CheckResourcePermission::hasExplicitPermissionArgument($route))->toBeTrue()
            ->and(CheckResourcePermission::PACKAGE_UNRESTRICTED_ROUTES)->not->toContain("settings.storage-migration.{$name}");
    }

    expect(app('router')->getRoutes()->getByName('settings.storage-migration.start')->gatherMiddleware())->toContain('throttle:6,1')
        ->and(app('router')->getRoutes()->getByName('settings.storage-migration.verify')->gatherMiddleware())->toContain('throttle:6,1');
});

it('rejects guests on every route', function (): void {
    $this->getJson(route('settings.storage-migration.status'))->assertUnauthorized();
    $this->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'r2'])->assertUnauthorized();
    $this->postJson(route('settings.storage-migration.verify'), ['disk' => 'r2'])->assertUnauthorized();
});

it('answers 403 on every route without settings.update and creates nothing', function (): void {
    $this->actingAs(storageHttpUser(granted: false));

    $this->getJson(route('settings.storage-migration.status'))->assertForbidden();
    $this->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'r2'])->assertForbidden();
    $this->postJson(route('settings.storage-migration.verify'), ['disk' => 'r2'])->assertForbidden();

    expect(StorageMigrationRun::query()->count())->toBe(0)
        ->and(storageHttpMediaDiskSetting())->toBeNull();
    Queue::assertNothingPushed();
});

it('serves every route to a user holding settings.update', function (): void {
    $this->actingAs(storageHttpUser());

    $this->getJson(route('settings.storage-migration.status'))->assertOk();
    $this->postJson(route('settings.storage-migration.verify'), ['disk' => 'r2'])->assertCreated();
    StorageMigrationRun::query()->update(['status' => StorageMigrationRun::STATUS_COMPLETED]);
    $this->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'r2'])->assertCreated();
});

it('starts a migration: creates the run, queues the job, flips media_disk', function (): void {
    $user = storageHttpUser();

    $response = $this->actingAs($user)
        ->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'r2'])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.run.mode', 'migrate')
        ->assertJsonPath('data.run.from_disk', 'local')
        ->assertJsonPath('data.run.to_disk', 'r2')
        ->assertJsonPath('data.run.status', 'pending');

    $run = StorageMigrationRun::query()->sole();

    expect($response->json('data.run.id'))->toBe($run->id)
        ->and($run->started_by_user_id)->toBe((string) $user->getKey())
        ->and(storageHttpMediaDiskSetting())->toBe('r2');

    Queue::assertPushed(RunStorageMigrationJob::class, fn (RunStorageMigrationJob $job): bool => $job->runId === $run->id);
});

it('fails the new run instead of leaving it pending when the job cannot be queued', function (): void {
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('queue backend down'));

    $this->actingAs(storageHttpUser())
        ->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'r2'])
        ->assertServerError();

    $run = StorageMigrationRun::query()->sole();

    expect($run->status)->toBe(StorageMigrationRun::STATUS_FAILED)
        ->and($run->error)->toContain('queue backend down')
        ->and($run->finished_at)->not->toBeNull();

    // Nothing is left blocking: the status shows no active run.
    $this->getJson(route('settings.storage-migration.status'))->assertJsonPath('data.active', null);
});

it('leaves a resumed run to its driver when the supplementary job cannot be queued', function (): void {
    // e.g. the CLI driving the run while the UI resumes the same pair.
    $run = storageHttpRun(StorageMigrationRun::MODE_MIGRATE, StorageMigrationRun::STATUS_RUNNING);
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('queue backend down'));

    $this->actingAs(storageHttpUser())
        ->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'r2'])
        ->assertServerError();

    expect($run->refresh()->status)->toBe(StorageMigrationRun::STATUS_RUNNING)
        ->and($run->error)->toBeNull()
        ->and($run->finished_at)->toBeNull()
        ->and(StorageMigrationRun::query()->count())->toBe(1);
});

it('keeps the CSP origin of a migration source while rows can still be served from it', function (): void {
    config()->set('filesystems.disks.local.url', 'https://old-storage.example.test/media');
    config()->set('filesystems.disks.r2.url', 'https://new-storage.example.test/media');
    config()->set('media-library.disk_name', 'r2');

    $csp = fn (): string => (string) (new SecurityHeaders)
        ->handle(Request::create('https://app.example.test/admin'), static fn (): Response => new Response('ok'))
        ->headers->get('Content-Security-Policy');

    expect($csp())->toContain('https://new-storage.example.test')
        ->not->toContain('https://old-storage.example.test');

    $run = storageHttpRun(StorageMigrationRun::MODE_MIGRATE, StorageMigrationRun::STATUS_RUNNING);

    expect($csp())->toContain('https://old-storage.example.test')
        ->toContain('https://new-storage.example.test');

    $run->update(['status' => StorageMigrationRun::STATUS_COMPLETED_WITH_ERRORS]);
    expect($csp())->toContain('https://old-storage.example.test');

    // A clean completion leaves no row on the source.
    $run->update(['status' => StorageMigrationRun::STATUS_COMPLETED]);
    expect($csp())->not->toContain('https://old-storage.example.test');
});

it('starts a verify run for a disk', function (): void {
    $this->actingAs(storageHttpUser())
        ->postJson(route('settings.storage-migration.verify'), ['disk' => 'r2'])
        ->assertCreated()
        ->assertJsonPath('data.run.mode', 'verify')
        ->assertJsonPath('data.run.from_disk', null)
        ->assertJsonPath('data.run.to_disk', 'r2');

    $run = StorageMigrationRun::query()->sole();
    Queue::assertPushed(RunStorageMigrationJob::class, fn (RunStorageMigrationJob $job): bool => $job->runId === $run->id);
});

it('returns the existing run for the same pair and refuses another pair with already_running', function (): void {
    $this->actingAs(storageHttpUser());

    $first = $this->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'r2'])->assertCreated();

    $this->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'r2'])
        ->assertCreated()
        ->assertJsonPath('data.run.id', $first->json('data.run.id'));

    $this->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'do'])
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('errors.reason', 'already_running');

    $this->postJson(route('settings.storage-migration.verify'), ['disk' => 'do'])
        ->assertStatus(422)
        ->assertJsonPath('errors.reason', 'already_running');

    expect(StorageMigrationRun::query()->count())->toBe(1)
        ->and(storageHttpMediaDiskSetting())->toBe('r2');
});

it('refuses start and verify with queue_sync on a sync queue, before any side effect', function (): void {
    config()->set('queue.default', 'sync');
    $this->actingAs(storageHttpUser());

    $this->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'r2'])
        ->assertStatus(422)
        ->assertJsonPath('errors.reason', 'queue_sync')
        ->assertJsonPath('message', __('sk-storage.reason.queue_sync'));

    $this->postJson(route('settings.storage-migration.verify'), ['disk' => 'r2'])
        ->assertStatus(422)
        ->assertJsonPath('errors.reason', 'queue_sync');

    expect(StorageMigrationRun::query()->count())->toBe(0)
        ->and(storageHttpMediaDiskSetting())->toBeNull();
    Queue::assertNothingPushed();

    $this->getJson(route('settings.storage-migration.status'))->assertJsonPath('data.queue_sync', true);
});

it('maps an engine refusal to 422 with its reason', function (): void {
    config()->set('filesystems.disks.do.visibility', 'public');

    $this->actingAs(storageHttpUser())
        ->postJson(route('settings.storage-migration.start'), ['from' => 'local', 'to' => 'do'])
        ->assertStatus(422)
        ->assertJsonPath('errors.reason', 'visibility_mismatch');

    expect(StorageMigrationRun::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('validates the disks', function (): void {
    $this->actingAs(storageHttpUser());

    $this->postJson(route('settings.storage-migration.start'), ['from' => 'r2', 'to' => 'r2'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['to']);

    $this->postJson(route('settings.storage-migration.start'), ['from' => 'public', 'to' => 'r2'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['from']);

    $this->postJson(route('settings.storage-migration.start'), ['disk' => 'r2'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['from', 'to']);

    $this->postJson(route('settings.storage-migration.verify'), ['disk' => 'public'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['disk']);

    $this->postJson(route('settings.storage-migration.verify'), ['from' => 'local', 'to' => 'r2'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['disk']);

    expect(StorageMigrationRun::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('returns the I10 status payload', function (): void {
    storageHttpRun('verify', StorageMigrationRun::STATUS_COMPLETED, ['finished_at' => now()->subHours(2)]);
    $lastVerify = storageHttpRun('verify', StorageMigrationRun::STATUS_COMPLETED_WITH_ERRORS, [
        'missing' => 1,
        'report' => [['media_id' => 7, 'status' => 'missing_target', 'key' => '7/doc.bin', 'message' => null]],
        'started_at' => now()->subHour(),
        'finished_at' => now()->subMinutes(30),
    ]);
    $last = storageHttpRun('migrate', StorageMigrationRun::STATUS_FAILED, ['error' => 'boom', 'cursor_media_id' => 42, 'started_by_user_id' => 'secret-user']);
    $active = storageHttpRun('migrate', StorageMigrationRun::STATUS_RUNNING, ['from_disk' => 'r2', 'to_disk' => 'do', 'total' => 10, 'processed' => 3]);

    $data = $this->actingAs(storageHttpUser())
        ->getJson(route('settings.storage-migration.status'))
        ->assertOk()
        ->json('data');

    $runKeys = ['id', 'mode', 'from_disk', 'to_disk', 'status', 'total', 'processed', 'migrated', 'skipped', 'missing', 'mismatched', 'failed', 'remaining_on_source', 'report', 'error', 'started_at', 'finished_at'];

    expect(array_keys($data))->toBe(['active', 'last', 'last_verify', 'disks', 'queue_sync', 'rclone'])
        ->and(array_keys($data['active']))->toBe($runKeys)
        ->and(array_keys($data['last']))->toBe($runKeys)
        ->and(array_keys($data['last_verify']))->toBe($runKeys)
        ->and($data['active']['id'])->toBe($active->id)
        ->and($data['active']['processed'])->toBe(3)
        ->and($data['active']['report'])->toBe([])
        ->and($data['last']['id'])->toBe($last->id)
        ->and($data['last']['error'])->toBe('boom')
        ->and($data['last_verify']['id'])->toBe($lastVerify->id)
        ->and($data['last_verify']['report'])->toBe([['media_id' => 7, 'status' => 'missing_target', 'key' => '7/doc.bin', 'message' => null]])
        ->and($data['last_verify']['finished_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/')
        ->and($data['last']['finished_at'])->toBeNull()
        ->and($data['queue_sync'])->toBeFalse()
        ->and($data['rclone'])->toBeBool()
        ->and(array_column($data['disks'], 'value'))->toBe(['local', 'do', 's3', 'hetzner', 'r2'])
        ->and(collect($data['disks'])->pluck('configured', 'value')->all())->toMatchArray(['local' => true, 'do' => true, 'r2' => true]);

    // The resume cursor and the starter's user id never leave the server.
    // A verify finishing after the migration does not replace `last`.
    $newerVerify = storageHttpRun('verify', StorageMigrationRun::STATUS_COMPLETED);
    $after = $this->getJson(route('settings.storage-migration.status'))->json('data');

    expect($after['last']['id'])->toBe($last->id)
        ->and($after['last']['mode'])->toBe('migrate')
        ->and($after['last_verify']['id'])->toBe($newerVerify->id);

    expect(json_encode($data))->not->toContain('cursor_media_id')
        ->not->toContain('started_by_user_id')
        ->not->toContain('secret-user');
});

it('returns nulls when no run exists', function (): void {
    $this->actingAs(storageHttpUser())
        ->getJson(route('settings.storage-migration.status'))
        ->assertOk()
        ->assertJsonPath('data.active', null)
        ->assertJsonPath('data.last', null)
        ->assertJsonPath('data.last_verify', null);
});
