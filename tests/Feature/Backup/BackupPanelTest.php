<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Backups — the endpoints of Settings > Backups and the queued run
|--------------------------------------------------------------------------
|
| Real vendor routes, spatie's role middleware, the framework's password gate
| and a real `database` queue with a real worker. spatie/laravel-backup is not
| installed here: `backup:run` is a fake command, its failure event is fired by
| name, and only the "is it installed" answer is replaced. No class may be
| declared under its namespace, or BackupStatusCheckTest would see it as
| installed in the same process.
|
*/

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Configuration\Exceptions as ExceptionConfiguration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Lvntr\StarterKit\Console\Doctor\Checks\BackupStatusCheck;
use Lvntr\StarterKit\Domain\Backup\BackupArchives;
use Lvntr\StarterKit\Domain\Backup\BackupRunState;
use Lvntr\StarterKit\Domain\Backup\Jobs\RunBackupJob;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Exceptions\ApiExceptionHandler;
use Lvntr\StarterKit\Http\Middleware\PreventDuringImpersonation;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Models\Role;

require_once dirname(__DIR__).'/Passkeys/PasskeyHttpTestCase.php';

uses(PasskeyHttpTestCase::class);

const BKP_URL = '/settings/backups';

class BkpInstalledArchives extends BackupArchives
{
    public function installed(): bool
    {
        return true;
    }
}

class BkpCommand extends Command implements Isolatable
{
    protected $signature = 'backup:run';

    /** @var list<mixed> the --isolated value of every run */
    public static array $runs = [];

    public static ?Closure $during = null;

    public function handle(): int
    {
        self::$runs[] = $this->option('isolated');

        return (int) (self::$during === null ? 0 : (self::$during)());
    }
}

class BkpPassThrough
{
    public function handle(mixed $request, Closure $next): mixed
    {
        return $next($request);
    }
}

function bkpUser(string $role): User
{
    $user = User::withoutEvents(fn (): User => User::query()->create([
        'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => "{$role}@backup.test", 'password' => 'x', 'status' => 'active',
    ]));
    $user->forceFill(['email_verified_at' => now()])->saveQuietly();
    Role::findOrCreate($role, 'web');

    return $user->assignRole($role)->refresh();
}

/** Puts an archive on a disk, `$age` hours old. */
function bkpArchive(string $name = 'one.zip', string $disk = 'backups', int $age = 1, string $content = 'zip-content'): string
{
    Storage::disk($disk)->put("sk-app/{$name}", $content);
    touch(Storage::disk($disk)->path("sk-app/{$name}"), now()->subHours($age)->getTimestamp());

    return hash('sha256', "{$disk}|sk-app/{$name}");
}

function bkpConfirmed(): void
{
    test()->withSession(['auth.password_confirmed_at' => time()]);
}

function bkpStart(): TestResponse
{
    return test()->postJson(BKP_URL);
}

function bkpWork(): void
{
    Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
}

/** @return array<string, mixed>|null */
function bkpRun(): ?array
{
    return test()->getJson(BKP_URL)->assertOk()->json('data.run');
}

/** Fails the way Spatie's command does: the event, then the exit code. */
function bkpFailWith(string $message, int $exitCode = 1): Closure
{
    return function () use ($message, $exitCode): int {
        event(RunBackupJob::FAILURE_EVENT, [(object) ['exception' => new RuntimeException($message)]]);

        return $exitCode;
    };
}

/** @return list<array{event: string, properties: array<string, mixed>, causer: string|null}> */
function bkpAudit(): array
{
    return DB::table('activity_log')->where('log_name', 'audit')->orderBy('id')->get()
        ->map(fn (object $row): array => [
            'event' => $row->event,
            'properties' => json_decode($row->properties, true),
            'causer' => $row->causer_id,
        ])->all();
}

/** A disk whose listing is made by `$listing`. */
function bkpDisk(string $name, Closure $listing): void
{
    $root = Storage::disk('backups')->path('');
    $adapter = new class($root, $listing) extends LocalFilesystemAdapter
    {
        public function __construct(string $root, private Closure $listing)
        {
            parent::__construct($root);
        }

        public function listContents(string $path, bool $deep): iterable
        {
            yield from ($this->listing)();
        }
    };

    Storage::set($name, new FilesystemAdapter(new Filesystem($adapter), $adapter, []));
}

beforeEach(function (): void {
    config([
        'backup.backup.name' => 'sk-app',
        'backup.backup.destination.disks' => ['backups'],
        'queue.default' => 'database',
        'queue.connections.database' => ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
        'queue.connections.sync' => ['driver' => 'sync'],
        'queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'],
    ]);
    app()->forgetInstance('queue.failer');

    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    Schema::create('failed_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });

    Storage::fake('backups');
    Storage::fake('offsite');

    app()->bind(BackupArchives::class, BkpInstalledArchives::class);
    BkpCommand::$runs = [];
    BkpCommand::$during = null;
    app(Kernel::class)->registerCommand(new BkpCommand);

    // Both come from Bootstrap in a consumer app.
    app('router')->aliasMiddleware('role', RoleMiddleware::class);
    ApiExceptionHandler::register(new ExceptionConfiguration(app(ExceptionHandler::class)));

    $this->admin = bkpUser('system_admin');
    $this->actingAs($this->admin);
});

dataset('bkp routes', [
    'index' => ['GET', ''],
    'start' => ['POST', ''],
    'download' => ['GET', '/{archive}/download'],
    'remove' => ['DELETE', '/{archive}'],
]);

dataset('bkp archive routes', [
    'download' => ['GET', '/{archive}/download'],
    'remove' => ['DELETE', '/{archive}'],
]);

it('lets nobody but system_admin in', function (string $method, string $path): void {
    $uri = BKP_URL.str_replace('{archive}', bkpArchive(), $path);
    bkpConfirmed();

    $this->actingAs(bkpUser('admin'));
    $this->json($method, $uri)->assertForbidden();

    // The controller holds on its own when an override stub drops the role from the route.
    app('router')->aliasMiddleware('role', BkpPassThrough::class);
    $this->json($method, $uri)->assertForbidden();

    auth()->logout();
    $this->json($method, $uri)->assertUnauthorized();

    Storage::disk('backups')->assertExists('sk-app/one.zip');
    expect(DB::table('jobs')->count())->toBe(0)->and(bkpAudit())->toBe([]);
})->with('bkp routes');

it('asks for a recent password before a download or a delete', function (string $method, string $path): void {
    $uri = BKP_URL.str_replace('{archive}', bkpArchive(), $path);

    $this->json($method, $uri)->assertStatus(423);

    $this->withSession(['auth.password_confirmed_at' => time() - 100_000]);
    $this->json($method, $uri)->assertStatus(423);

    // The role comes first: another user learns nothing by confirming.
    $this->actingAs(bkpUser('admin'));
    $this->json($method, $uri)->assertForbidden();

    Storage::disk('backups')->assertExists('sk-app/one.zip');
    expect(bkpAudit())->toBe([]);
})->with('bkp archive routes');

it('stays shut while signed in as another user', function (string $method, string $path): void {
    config(['starter-kit.impersonation' => ['enabled' => true, 'roles' => ['system_admin']]]);
    // The provider attaches it on web requests only; its own method, not a copy.
    // The kernel comes first: it is what gives the router its `web` group.
    app(HttpKernel::class);
    $provider = app()->getProvider(StarterKitServiceProvider::class);
    (new ReflectionMethod($provider, 'attachImpersonationGuardMiddleware'))->invoke($provider, app('router'));

    $target = bkpUser('admin');
    $uri = BKP_URL.str_replace('{archive}', bkpArchive(), $path);

    $this->actingAs($target)->withSession([
        'auth.password_confirmed_at' => time(),
        ImpersonationSession::IMPERSONATOR_ID => $this->admin->id,
        ImpersonationSession::IMPERSONATED_ID => $target->id,
        ImpersonationSession::IMPERSONATOR_FINGERPRINT => hash('sha256', $this->admin->getAuthPassword()),
    ]);

    // The message tells this refusal from the one for the role.
    $this->json($method, $uri)->assertForbidden()->assertJsonPath('message', __(PreventDuringImpersonation::MESSAGE_KEY));

    Storage::disk('backups')->assertExists('sk-app/one.zip');
    expect(DB::table('jobs')->count())->toBe(0)->and(bkpAudit())->toBe([]);
})->with([
    'start' => ['POST', ''],
    'download' => ['GET', '/{archive}/download'],
    'remove' => ['DELETE', '/{archive}'],
]);

it('lists the zip files of the backup folder, newest first, over all disks', function (): void {
    config(['backup.backup.destination.disks' => ['backups', 'offsite']]);
    $old = bkpArchive('old.zip', age: 30);
    $new = bkpArchive('new.ZIP', 'offsite', age: 2, content: '12345');
    bkpArchive('notes.txt');
    Storage::disk('backups')->put('other-app/foreign.zip', 'x');
    Storage::disk('backups')->makeDirectory('sk-app/folder.zip');

    $data = $this->getJson(BKP_URL)->assertOk()->json('data');

    expect($data)->toMatchArray(['installed' => true, 'can_start' => true, 'start_blocked_reason' => null, 'run' => null, 'disk_errors' => []])
        ->and($data['archives'])->toBe([
            ['id' => $new, 'disk' => 'offsite', 'name' => 'new.ZIP', 'size' => 5, 'created_at' => now()->subHours(2)->toIso8601String(), 'is_newest' => true, 'can_download' => true],
            ['id' => $old, 'disk' => 'backups', 'name' => 'old.zip', 'size' => 11, 'created_at' => now()->subHours(30)->toIso8601String(), 'is_newest' => false, 'can_download' => true],
        ]);
});

it('shows the 200 newest archives', function (): void {
    bkpDisk('backups', function (): iterable {
        foreach (range(1, 205) as $i) {
            yield new FileAttributes("sk-app/{$i}.zip", 1, null, $i);
        }
    });

    $names = array_column($this->getJson(BKP_URL)->assertOk()->json('data.archives'), 'name');

    expect($names)->toHaveCount(200)->and($names[0])->toBe('205.zip')->and($names[199])->toBe('6.zip');
});

it('asks for size and date when the listing leaves them out', function (): void {
    bkpArchive('ftp.zip', age: 3);
    bkpDisk('backups', fn (): array => [new FileAttributes('sk-app/ftp.zip')]);

    $this->getJson(BKP_URL)->assertOk()->assertJsonPath('data.archives.0.size', 11)
        ->assertJsonPath('data.archives.0.created_at', now()->subHours(3)->toIso8601String());
});

it('names the disk it cannot read and still shows the others', function (): void {
    config(['backup.backup.destination.disks' => ['broken', 'missing-disk', 'offsite']]);
    $id = bkpArchive(disk: 'offsite');
    bkpDisk('broken', fn () => throw new RuntimeException('Denied for ada@example.com '.str_repeat('x', 900)));

    $data = $this->getJson(BKP_URL)->assertOk()->json('data');

    expect(array_column($data['archives'], 'id'))->toBe([$id])
        ->and(array_column($data['disk_errors'], 'disk'))->toBe(['broken', 'missing-disk'])
        ->and($data['disk_errors'][0]['message'])->toContain('a***@example.com')->not->toContain('ada@')
        ->and(mb_strlen($data['disk_errors'][0]['message']))->toBe(500);

    bkpConfirmed();
    $this->get(BKP_URL."/{$id}/download")->assertOk();
});

it('takes no path and no id it did not list itself', function (string $method, string $path, string $id): void {
    bkpArchive();
    Storage::disk('backups')->put('other-app/foreign.zip', 'x');
    Storage::disk('backups')->put('sk-app/notes.txt', 'x');
    bkpConfirmed();

    $this->json($method, BKP_URL.str_replace('{archive}', $id, $path))->assertNotFound();

    Storage::disk('backups')->assertExists(['sk-app/one.zip', 'other-app/foreign.zip', 'sk-app/notes.txt']);
    expect(bkpAudit())->toBe([]);
})->with('bkp archive routes')->with([
    'traversal' => ['..%2F..%2F.env'],
    'a file name' => ['one.zip'],
    'an unknown id' => [str_repeat('a', 64)],
    'an archive of another app' => [hash('sha256', 'backups|other-app/foreign.zip')],
    'a file that is not a zip' => [hash('sha256', 'backups|sk-app/notes.txt')],
    'a disk that is no destination' => [hash('sha256', 'offsite|sk-app/one.zip')],
]);

it('streams the archive and records the download before the first byte', function (): void {
    $id = bkpArchive();
    bkpConfirmed();

    $response = $this->get(BKP_URL."/{$id}/download")->assertOk()->assertDownload('one.zip');

    // The callback has not run yet.
    expect(bkpAudit())->toBe([
        ['event' => 'downloaded', 'properties' => ['disk' => 'backups', 'name' => 'one.zip'], 'causer' => $this->admin->id],
    ])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Type'))->toBe('application/zip')
        ->and($response->headers->get('Content-Length'))->toBe('11')
        ->and($response->streamedContent())->toBe('zip-content');
});

it('does not give an archive the active backup may still be writing', function (): void {
    $old = bkpArchive();
    bkpConfirmed();
    bkpStart()->assertStatus(202);
    $new = bkpArchive('two.zip', age: 0);

    $this->getJson(BKP_URL."/{$new}/download")->assertStatus(409)
        ->assertJsonPath('message', __('sk-backups.errors.download_while_written'));
    $this->get(BKP_URL."/{$old}/download")->assertOk();

    $this->travel(2)->minutes();
    $this->getJson(BKP_URL."/{$new}/download")->assertStatus(409);

    bkpWork();
    $this->get(BKP_URL."/{$new}/download")->assertOk();
});

it('does not give an archive that changed within the last minute, whoever started the backup', function (): void {
    $id = bkpArchive(age: 0);
    bkpConfirmed();

    $this->getJson(BKP_URL)->assertOk()->assertJsonPath('data.archives.0.can_download', false);
    $this->getJson(BKP_URL."/{$id}/download")->assertStatus(409)
        ->assertJsonPath('message', __('sk-backups.errors.download_while_written'));

    $this->travel(61)->seconds();
    $this->getJson(BKP_URL)->assertOk()->assertJsonPath('data.archives.0.can_download', true);
    $this->get(BKP_URL."/{$id}/download")->assertOk();
});

it('says so when the disk lists an archive but does not give it', function (): void {
    bkpDisk('backups', fn (): array => [new FileAttributes('sk-app/gone.zip', 1, null, 1)]);
    bkpConfirmed();

    $this->getJson(BKP_URL.'/'.hash('sha256', 'backups|sk-app/gone.zip').'/download')->assertStatus(503);

    expect(bkpAudit())->toBe([]);
});

it('deletes one archive and records it', function (): void {
    $id = bkpArchive();
    bkpArchive('two.zip');
    bkpConfirmed();

    $this->deleteJson(BKP_URL."/{$id}")->assertOk();

    Storage::disk('backups')->assertMissing('sk-app/one.zip')->assertExists('sk-app/two.zip');
    expect(bkpAudit())->toBe([
        ['event' => 'deleted', 'properties' => ['disk' => 'backups', 'name' => 'one.zip'], 'causer' => $this->admin->id],
    ]);

    $this->deleteJson(BKP_URL."/{$id}")->assertNotFound();
});

it('keeps no audit row for a delete the disk refused', function (bool $throws): void {
    $id = bkpArchive();
    $disk = Mockery::mock(Storage::disk('backups'))->makePartial();
    $throws
        ? $disk->shouldReceive('delete')->andThrow(new RuntimeException('read only'))
        : $disk->shouldReceive('delete')->andReturnFalse();
    Storage::set('backups', $disk);
    bkpConfirmed();

    $this->deleteJson(BKP_URL."/{$id}")->assertStatus(503);

    expect(bkpAudit())->toBe([]);
})->with(['false' => false, 'exception' => true]);

it('queues a backup, runs it once and reports each step', function (): void {
    bkpStart()->assertStatus(202)
        ->assertJsonPath('data.run.status', 'queued')
        ->assertJsonPath('data.run.finished_at', null)
        ->assertJsonPath('data.run.error', null);

    expect(BkpCommand::$runs)->toBe([])
        ->and(bkpAudit())->toBe([['event' => 'created', 'properties' => ['disks' => ['backups']], 'causer' => $this->admin->id]]);

    $during = null;
    BkpCommand::$during = function () use (&$during): int {
        $during = bkpRun()['status'];

        return 0;
    };
    bkpWork();

    expect($during)->toBe('running')
        ->and(BkpCommand::$runs)->toHaveCount(1)
        // Its own code: 0 would read as success when another run holds the lock.
        ->and((int) BkpCommand::$runs[0])->toBe(RunBackupJob::LOCKED_EXIT_CODE)
        ->and(bkpRun())->toMatchArray(['status' => 'succeeded', 'error' => null])
        ->and(bkpRun()['finished_at'])->not->toBeNull();

    bkpStart()->assertStatus(202);
});

it('refuses a second start while one is active, and a delete too', function (): void {
    $id = bkpArchive();
    bkpConfirmed();
    bkpStart()->assertStatus(202);

    foreach (['queued', 'running'] as $status) {
        bkpStart()->assertStatus(409);
        $this->deleteJson(BKP_URL."/{$id}")->assertStatus(409);

        $data = $this->getJson(BKP_URL)->assertOk()->json('data');
        expect($data['run']['status'])->toBe($status)
            ->and($data['can_start'])->toBeFalse()
            ->and($data['start_blocked_reason'])->toBe(__('sk-backups.blocked.active'));

        app(BackupRunState::class)->claim(Cache::get('starter-kit:backup-run')['id'], 60);
    }

    Storage::disk('backups')->assertExists('sk-app/one.zip');
    expect(DB::table('jobs')->count())->toBe(1)->and(bkpAudit())->toHaveCount(1);
});

it('refuses to start where a backup would run inside the request or get lost', function (array $connection): void {
    config(['queue.default' => 'other', 'queue.connections.other' => $connection]);

    expect(bkpStart()->assertUnprocessable()->json('message'))->toContain('"other"')
        ->and($this->getJson(BKP_URL)->json('data'))->toMatchArray(['can_start' => false, 'run' => null])
        ->and($this->getJson(BKP_URL)->json('data.start_blocked_reason'))->toContain('"other"')
        ->and(BkpCommand::$runs)->toBe([])
        ->and(bkpAudit())->toBe([]);
})->with([
    'sync' => [['driver' => 'sync']],
    'deferred' => [['driver' => 'deferred']],
    'background' => [['driver' => 'background']],
    'null' => [['driver' => 'null']],
    'failover onto sync' => [['driver' => 'failover', 'connections' => ['database', 'sync']]],
]);

it('asks for the connection the job is routed to, not only the default one', function (): void {
    config(['queue.connections.inline' => ['driver' => 'sync']]);
    app('queue')->route(RunBackupJob::class, connection: 'inline');
    expect(bkpStart()->assertUnprocessable()->json('message'))->toContain('"inline"');

    config(['queue.default' => 'inline']);
    app('queue')->route(RunBackupJob::class, connection: 'database');
    bkpStart()->assertStatus(202);
    expect(BkpCommand::$runs)->toBe([])->and(DB::table('jobs')->count())->toBe(1);
});

it('does not start when the cache keeps nothing', function (): void {
    config(['cache.default' => 'null', 'cache.stores.null' => ['driver' => 'null']]);

    bkpStart()->assertStatus(503)->assertJsonPath('message', __('sk-backups.errors.state_not_saved'));
    expect(DB::table('jobs')->count())->toBe(0)->and(bkpAudit())->toBe([]);
});

it('answers without the package', function (): void {
    $id = bkpArchive();
    app()->bind(BackupArchives::class, fn (): BackupArchives => new BackupArchives);
    bkpConfirmed();

    $this->getJson(BKP_URL)->assertOk()->assertJsonPath('data', [
        'installed' => false,
        'can_start' => false,
        'start_blocked_reason' => __('sk-backups.blocked.not_installed'),
        'run' => null,
        'archives' => [],
        'disk_errors' => [],
    ]);
    bkpStart()->assertUnprocessable();
    $this->getJson(BKP_URL."/{$id}/download")->assertNotFound();
    $this->deleteJson(BKP_URL."/{$id}")->assertNotFound();
});

it('frees the button when the queue does not take the job', function (): void {
    Schema::rename('jobs', 'jobs_away');

    bkpStart()->assertStatus(503);
    expect(bkpRun())->toBeNull()->and(bkpAudit())->toBe([]);

    Schema::rename('jobs_away', 'jobs');
    bkpStart()->assertStatus(202);
});

it('reads the exit code and shows the masked cause', function (): void {
    BkpCommand::$during = bkpFailWith('Dump failed for ada@example.com '.str_repeat('x', 900));
    bkpStart();
    bkpWork();

    $run = bkpRun();

    expect($run['status'])->toBe('failed')
        ->and($run['error'])->toStartWith('Dump failed for a***@example.com')
        ->and(mb_strlen($run['error']))->toBe(500)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);

    // The cause belongs to that run only.
    BkpCommand::$during = fn (): int => 1;
    bkpStart()->assertStatus(202);
    bkpWork();

    expect(bkpRun())->toMatchArray(['status' => 'failed', 'error' => __('sk-backups.run_errors.failed')]);
});

it('keeps the cause of a destination that failed inside a successful run', function (): void {
    BkpCommand::$during = bkpFailWith('Could not connect to disk offsite', 0);
    bkpStart();
    bkpWork();

    expect(bkpRun())->toMatchArray(['status' => 'succeeded', 'error' => 'Could not connect to disk offsite']);
});

it('does not run again when the command throws', function (): void {
    BkpCommand::$during = fn () => throw new RuntimeException('No such command');
    bkpStart();
    bkpWork();
    bkpWork();

    expect(BkpCommand::$runs)->toHaveCount(1)
        ->and(bkpRun())->toMatchArray(['status' => 'failed', 'error' => 'No such command'])
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('fails when another backup holds the lock', function (): void {
    $lock = Cache::store()->getStore()->lock('framework'.DIRECTORY_SEPARATOR.'command-backup:run', 3600);
    expect($lock->get())->toBeTrue();
    bkpStart();
    bkpWork();

    expect(BkpCommand::$runs)->toBe([])
        ->and(bkpRun())->toMatchArray(['status' => 'failed', 'error' => __('sk-backups.run_errors.locked')]);
});

it('lets the job delivered again during a long backup end without a word', function (): void {
    BkpCommand::$during = function (): int {
        // Past retry_after: the queue gives the same job to a second worker.
        $this->travel(100)->seconds();
        expect(DB::table('jobs')->value('attempts'))->toEqual(1);
        bkpWork();
        expect(DB::table('jobs')->count())->toBe(0);

        return 0;
    };
    bkpStart();
    bkpWork();

    expect(BkpCommand::$runs)->toHaveCount(1)
        ->and(bkpRun())->toMatchArray(['status' => 'succeeded', 'error' => null])
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('counts a run past its time as failed, and its late job does nothing', function (): void {
    config(['starter-kit.backups.timeout' => 600]);
    bkpStart()->assertStatus(202);

    $this->travel(600)->seconds();
    bkpStart()->assertStatus(409);

    $this->travel(1)->seconds();
    expect(bkpRun())->toMatchArray(['status' => 'failed', 'error' => __('sk-backups.run_errors.interrupted')])
        ->and(bkpRun()['finished_at'])->not->toBeNull();

    bkpWork();
    expect(BkpCommand::$runs)->toBe([])->and(DB::table('jobs')->count())->toBe(0);

    bkpStart()->assertStatus(202);
});

it('leaves a newer run alone when the job of a replaced one arrives or dies', function (): void {
    $state = app(BackupRunState::class);
    $old = $state->start(1)['id'];
    $this->travel(2)->hours();
    $new = $state->start(1)['id'];

    (new RunBackupJob($old))->handle($state);
    (new RunBackupJob($old))->failed(new RuntimeException('killed'));
    $state->succeed($old);
    $state->forget($old);

    expect(BkpCommand::$runs)->toBe([])
        ->and($state->forPanel()['status'])->toBe('queued')
        ->and(Cache::get('starter-kit:backup-run')['id'])->toBe($new);
});

it('marks a run the timeout killed as failed, but never a finished one', function (): void {
    $state = app(BackupRunState::class);
    $id = $state->start(1)['id'];
    $state->claim($id, 60);

    (new RunBackupJob($id))->failed(new RuntimeException('has timed out'));
    expect($state->forPanel())->toMatchArray(['status' => 'failed', 'error' => __('sk-backups.run_errors.interrupted')]);

    $id = $state->start(1)['id'];
    $state->claim($id, 60);
    $state->succeed($id);
    (new RunBackupJob($id))->failed(new RuntimeException('late'));
    expect($state->forPanel()['status'])->toBe('succeeded');
});

it('takes timeout and queue from the config, and holds without the block', function (): void {
    config(['starter-kit.backups' => ['timeout' => 120, 'queue' => 'backups']]);
    $job = new RunBackupJob('x');
    expect([$job->timeout, $job->queue, $job->tries, $job->failOnTimeout])->toBe([120, 'backups', 2, true]);

    // A config file published before the block existed.
    config(['starter-kit.backups' => null]);
    $job = new RunBackupJob('x');
    expect([$job->timeout, $job->queue])->toBe([3600, null]);
});

it('passes the doctor timeout on, although the listing wraps it', function (): void {
    bkpDisk('backups', fn () => throw new RuntimeException('__doctor_check_timeout__'));

    expect(fn () => (new BackupStatusCheck)->run())->toThrow(RuntimeException::class, '__doctor_check_timeout__');

    try {
        (new BackupStatusCheck)->run();
    } catch (Throwable $e) {
        // DoctorCommand compares the whole message.
        expect($e->getMessage())->toBe('__doctor_check_timeout__');
    }
});
