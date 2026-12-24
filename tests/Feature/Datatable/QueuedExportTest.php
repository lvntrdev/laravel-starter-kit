<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions as ExceptionsFacade;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\DatatableExport\ExportDatatableJob;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Exceptions\ApiExceptionHandler;
use Lvntr\StarterKit\Facades\DatatableExports;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Http\Middleware\PreventDuringImpersonation;
use Lvntr\StarterKit\Http\Responses\DatatableQueryBuilder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;
use Spatie\Permission\Traits\HasRoles;
use Spatie\QueryBuilder\QueryBuilderRequest;

/*
|--------------------------------------------------------------------------
| Queued CSV export — permission boundary and job contract
|--------------------------------------------------------------------------
|
| A test export (`qex-items`) is registered over a local table whose rows
| belong to a user, so the source scope is observable in the file. The kit's
| own `users` source needs App\Models\User, which this suite must not load
| (see UserExportTest): only its registration is asserted.
|
| The `status` column lives on a local users table; the shared `users` shim
| has none.
|
*/

class QueuedExportTestUser extends Authenticatable
{
    use HasRoles, Notifiable;

    protected $table = 'qex_users';

    protected $guarded = [];

    protected string $guard_name = 'web';
}

class QueuedExportTestItem extends Model
{
    protected $table = 'qex_items';

    protected $guarded = [];
}

/** What the source closure saw while the job was running it. */
final class QexSeen
{
    /** @var array<string, mixed>|null */
    public static ?array $context = null;

    public static bool $throw = false;
}

const QEX_TABLES = ['qex_users', 'qex_items', 'notifications', 'activity_log', 'role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'];

function qexSchema(): void
{
    foreach (QEX_TABLES as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('qex_users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->string('status')->default('active');
        $table->string('timezone')->nullable();
        $table->timestamp('password_changed_at')->nullable();
        $table->timestamps();
    });

    Schema::create('qex_items', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('owner_id');
        $table->string('name');
        $table->string('kind');
        $table->timestamps();
    });

    Schema::create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable()->index();
        $table->text('description');
        $table->nullableMorphs('subject', 'subject');
        $table->string('event')->nullable();
        $table->nullableMorphs('causer', 'causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });

    foreach (['permissions', 'roles'] as $name) {
        Schema::create($name, function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            // Eloquent caches a model's column list for the whole process: without
            // the kit's sort_order on roles, later Role writes would be guarded.
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
    }

    foreach (['model_has_permissions' => 'permission_id', 'model_has_roles' => 'role_id'] as $name => $key) {
        Schema::create($name, function (Blueprint $table) use ($key): void {
            $table->unsignedBigInteger($key);
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
    }

    Schema::create('role_has_permissions', function (Blueprint $table): void {
        $table->unsignedBigInteger('permission_id');
        $table->unsignedBigInteger('role_id');
    });

    (require __DIR__.'/../../../database/migrations/2026_12_05_100000_create_notifications_table.php')->up();
}

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'queue.default' => 'sync',
        'broadcasting.default' => 'null',
        'permission.teams' => false,
        'auth.providers.users.model' => QueuedExportTestUser::class,
        'app.display_timezone' => 'UTC',
        'starter-kit.datatable.export_disk' => 'exports',
        'starter-kit.datatable.export_retention_hours' => 24,
        'starter-kit.datatable.export_queued_max_rows' => 100,
    ]);

    Storage::fake('exports');
    qexSchema();
    app()->register(PermissionServiceProvider::class);
    ApiExceptionHandler::register(new Exceptions(app(ExceptionHandler::class)));

    // Lazy on purpose: the job swaps app('request').
    app()->bind(QueryBuilderRequest::class, fn (): QueryBuilderRequest => QueryBuilderRequest::fromRequest(request()));

    QexSeen::$context = null;
    QexSeen::$throw = false;

    DatatableExports::register('qex-items', 'qex.export', static function (QueuedExportTestUser $user): DatatableQueryBuilder {
        QexSeen::$context = [
            'user' => Auth::hasUser() ? Auth::id() : null,
            'locale' => app()->getLocale(),
            'query' => request()->all(),
        ];

        if (QexSeen::$throw) {
            throw new RuntimeException('source failed');
        }

        return DatatableQueryBuilder::for(QueuedExportTestItem::query()->where('owner_id', $user->id))
            ->searchable(['name'])
            ->filterable(['kind'])
            ->sortable(['id', 'name'])
            ->columns([['key' => 'name', 'label' => 'sk-datatable.export_ready_title'], 'kind' => ['key' => 'kind', 'label' => 'Kind']]);
    });

    Role::create(['name' => 'exporter', 'guard_name' => 'web']);
    Permission::create(['name' => 'qex.export', 'guard_name' => 'web']);
    Role::findByName('exporter', 'web')->givePermissionTo('qex.export');
});

afterEach(function (): void {
    DatatableExports::forget('qex-items');

    foreach (QEX_TABLES as $table) {
        Schema::dropIfExists($table);
    }
});

function qexUser(string $name, bool $exporter = true): QueuedExportTestUser
{
    $user = QueuedExportTestUser::query()->create([
        'name' => $name,
        'email' => "{$name}@example.test",
        'password' => 'x',
        'password_changed_at' => now(),
    ])->refresh();

    if ($exporter) {
        $user->assignRole('exporter');
    }

    return $user;
}

function qexItem(QueuedExportTestUser $owner, string $name, string $kind = 'a'): void
{
    QueuedExportTestItem::query()->create(['owner_id' => $owner->id, 'name' => $name, 'kind' => $kind]);
}

/** @param  array<string, mixed>  $params */
function qexJob(QueuedExportTestUser $user, array $params = [], string $locale = 'en', ?string $uuid = null): ExportDatatableJob
{
    return new ExportDatatableJob('qex-items', $user->id, $uuid ?? (string) Str::uuid(), $locale, $params);
}

function qexRun(ExportDatatableJob $job): void
{
    app()->call([$job, 'handle']);
}

/** @return list<list<string>> parsed rows of the only stored file, BOM stripped */
function qexRows(): array
{
    $files = Storage::disk('exports')->allFiles('datatable-exports');
    expect($files)->toHaveCount(1);

    $body = preg_replace('/^\xEF\xBB\xBF/', '', Storage::disk('exports')->get($files[0]));

    return array_map(
        fn (string $line): array => str_getcsv($line, ',', '"', ''),
        array_values(array_filter(explode("\n", $body), fn (string $line): bool => $line !== '')),
    );
}

/** @return list<array<string, mixed>> */
function qexNotifications(): array
{
    return DB::table('notifications')->get()
        ->map(fn (object $row): array => json_decode($row->data, true))
        ->all();
}

function qexNothingProduced(): void
{
    expect(Storage::disk('exports')->allFiles())->toBe([])
        ->and(qexNotifications())->toBe([])
        ->and(QexSeen::$context)->toBeNull();
}

// ──────────────────────────────────────────────────────────────────────────────
// Start
// ──────────────────────────────────────────────────────────────────────────────

it('refuses to start for a guest', function (): void {
    Queue::fake();

    $this->postJson(route('datatable-exports.start', 'qex-items'))->assertUnauthorized();

    Queue::assertNothingPushed();
});

it('refuses to start without the export permission', function (): void {
    Queue::fake();

    $this->actingAs(qexUser('mallory', exporter: false))
        ->postJson(route('datatable-exports.start', 'qex-items'))
        ->assertForbidden();

    Queue::assertNothingPushed();
});

it('answers 404 for an unknown export key', function (): void {
    Queue::fake();

    $this->actingAs(qexUser('ayse'))
        ->postJson(route('datatable-exports.start', 'nope'))
        ->assertNotFound();

    Queue::assertNothingPushed();
});

it('answers 422 above the queued cap and dispatches nothing', function (): void {
    Queue::fake();
    $ayse = qexUser('ayse');
    qexItem($ayse, 'one');
    qexItem($ayse, 'two');
    config(['starter-kit.datatable.export_queued_max_rows' => 1]);

    $this->actingAs($ayse)->postJson(route('datatable-exports.start', 'qex-items'))->assertStatus(422);

    Queue::assertNothingPushed();
});

it('answers 400 for an invalid filter and dispatches nothing', function (): void {
    Queue::fake();

    $this->actingAs(qexUser('ayse'))
        ->postJson(route('datatable-exports.start', 'qex-items'), ['filter' => ['secret' => 'x']])
        ->assertStatus(400);

    Queue::assertNothingPushed();
});

it('dispatches with only filter, sort and columns in the payload', function (): void {
    Queue::fake();
    $ayse = qexUser('ayse');
    config(['starter-kit.datatable.export_queued_max_rows' => 1]);
    qexItem($ayse, 'one');

    $this->actingAs($ayse)->postJson(route('datatable-exports.start', 'qex-items'), [
        'filter' => ['kind' => 'a'],
        'sort' => '-name',
        'columns' => 'name',
        'page' => 3,
        'per_page' => 50,
        'userId' => 999,
        'locale' => 'xx',
    ])->assertStatus(202);

    Queue::assertPushed(ExportDatatableJob::class, function (ExportDatatableJob $job) use ($ayse): bool {
        expect($job->params)->toBe(['filter' => ['kind' => 'a'], 'sort' => '-name', 'columns' => 'name'])
            ->and($job->key)->toBe('qex-items')
            ->and($job->userId)->toBe($ayse->id)
            ->and($job->locale)->toBe(app()->getLocale())
            ->and(Str::isUuid($job->uuid))->toBeTrue();

        return true;
    });
    Queue::assertPushed(ExportDatatableJob::class, 1);
});

it('leaves a parameter the request did not carry out of the payload', function (): void {
    Queue::fake();

    $this->actingAs(qexUser('ayse'))
        ->postJson(route('datatable-exports.start', 'qex-items'), ['filter' => ['kind' => 'a']])
        ->assertStatus(202);

    Queue::assertPushed(ExportDatatableJob::class, fn (ExportDatatableJob $job): bool => $job->params === ['filter' => ['kind' => 'a']]);
});

// ──────────────────────────────────────────────────────────────────────────────
// Job — what ends up in the file
// ──────────────────────────────────────────────────────────────────────────────

it('writes only the rows the source scope allows for that user, even while somebody else is signed in', function (): void {
    $ayse = qexUser('ayse');
    $bob = qexUser('bob');
    qexItem($ayse, 'mine');
    qexItem($bob, 'theirs');
    Auth::setUser($bob);

    qexRun(qexJob($ayse));

    expect(array_column(array_slice(qexRows(), 1), 1))->toBe(['mine'])
        ->and(DB::table('notifications')->pluck('notifiable_id')->all())->toEqual([$ayse->id]);
});

it('applies the filters, sort, columns and locale of the original request', function (): void {
    Queue::fake();
    $ayse = qexUser('ayse');
    qexItem($ayse, 'alpha', 'a');
    qexItem($ayse, 'beta', 'b');
    qexItem($ayse, 'gamma', 'a');

    app()->setLocale('tr');
    $this->actingAs($ayse)->postJson(route('datatable-exports.start', 'qex-items'), [
        'filter' => ['kind' => 'a'],
        'sort' => '-name',
        'columns' => 'name',
    ])->assertStatus(202);
    $job = Queue::pushed(ExportDatatableJob::class)->first();

    expect($job->locale)->toBe('tr');

    // The worker has its own locale.
    app()->setLocale('en');
    qexRun($job);

    $rows = qexRows();

    expect($rows[0])->toBe(['ID', 'Dışa aktarma dosyanız hazır'])
        ->and(array_column(array_slice($rows, 1), 1))->toBe(['gamma', 'alpha'])
        ->and(qexNotifications()[0]['title'])->toBe('Dışa aktarma dosyanız hazır');
});

it('produces no file and no notification when access is lost after dispatch', function (Closure $revoke): void {
    Queue::fake();
    $ayse = qexUser('ayse');
    qexItem($ayse, 'one');

    $this->actingAs($ayse)->postJson(route('datatable-exports.start', 'qex-items'))->assertStatus(202);
    $job = Queue::pushed(ExportDatatableJob::class)->first();
    QexSeen::$context = null;

    $revoke($ayse);
    qexRun($job);

    qexNothingProduced();
})->with([
    'role removed' => [fn (QueuedExportTestUser $user) => QueuedExportTestUser::findOrFail($user->id)->removeRole('exporter')],
    'permission revoked from the role' => [fn () => Role::findByName('exporter', 'web')->revokePermissionTo('qex.export')],
    'revoked by another process, stale in the worker' => [function (QueuedExportTestUser $user): void {
        // What another process leaves behind: the rows and the shared cache
        // entry are gone, this process still holds what it loaded earlier.
        DB::table('role_has_permissions')->delete();
        Cache::forget(config('permission.cache.key'));

        // Control: without a reset in the job the export would still be allowed.
        expect(QueuedExportTestUser::findOrFail($user->id)->can('qex.export'))->toBeTrue();
    }],
    'banned' => [fn (QueuedExportTestUser $user) => QueuedExportTestUser::whereKey($user->id)->update(['status' => 'banned'])],
    'inactive' => [fn (QueuedExportTestUser $user) => QueuedExportTestUser::whereKey($user->id)->update(['status' => 'inactive'])],
    'account deleted' => [fn (QueuedExportTestUser $user) => QueuedExportTestUser::whereKey($user->id)->delete()],
]);

// ──────────────────────────────────────────────────────────────────────────────
// Job — context
// ──────────────────────────────────────────────────────────────────────────────

it('puts the previous guard user, request and locale back', function (bool $signedIn, bool $throws): void {
    $ayse = qexUser('ayse');
    $previousUser = $signedIn ? qexUser('bob') : null;
    Auth::forgetUser();

    if ($previousUser !== null) {
        Auth::setUser($previousUser);
    }

    $previousRequest = Request::create('http://localhost/somewhere', 'GET', ['page' => '9']);
    app()->instance('request', $previousRequest);
    app()->setLocale('en');
    QexSeen::$throw = $throws;

    $run = fn () => qexRun(qexJob($ayse, ['sort' => 'name'], 'tr'));
    $throws ? expect($run)->toThrow(RuntimeException::class, 'source failed') : $run();

    // The swap really happened...
    expect(QexSeen::$context)->toBe(['user' => $ayse->id, 'locale' => 'tr', 'query' => ['sort' => 'name']])
        // ...and was undone.
        ->and(Auth::hasUser())->toBe($signedIn)
        ->and($signedIn ? Auth::user() : null)->toBe($previousUser)
        ->and(app('request'))->toBe($previousRequest)
        ->and(request()->query('page'))->toBe('9')
        ->and(app()->getLocale())->toBe('en');
})->with([
    'signed in, success' => [true, false],
    'signed in, exception' => [true, true],
    'nobody signed in, success' => [false, false],
    'nobody signed in, exception' => [false, true],
]);

it('scans the disk for expired files at most once an hour', function (): void {
    $user = qexUser('ayse');
    $expire = function (string $path): void {
        Storage::disk('exports')->put($path, 'x');
        touch(Storage::disk('exports')->path($path), now()->subHours(25)->getTimestamp());
    };

    $expire('datatable-exports/a/b/c/first.csv');
    qexRun(qexJob($user));
    $expire('datatable-exports/a/b/c/second.csv');
    qexRun(qexJob($user));

    Storage::disk('exports')->assertMissing('datatable-exports/a/b/c/first.csv');
    Storage::disk('exports')->assertExists('datatable-exports/a/b/c/second.csv');

    $this->travel(61)->minutes();
    qexRun(qexJob($user));

    Storage::disk('exports')->assertMissing('datatable-exports/a/b/c/second.csv');
});

it('treats the same table in another language as a different export', function (): void {
    $user = qexUser('ayse');

    expect(qexJob($user, locale: 'tr')->uniqueId())->not->toBe(qexJob($user, locale: 'en')->uniqueId())
        ->and(qexJob($user)->uniqueId())->toBe(qexJob($user)->uniqueId());
});

it('drops the heartbeat once the run is over', function (bool $throws): void {
    $job = qexJob(qexUser('ayse'));
    QexSeen::$throw = $throws;

    $run = fn () => qexRun($job);
    $throws ? expect($run)->toThrow(RuntimeException::class) : $run();

    expect(Cache::has(ExportDatatableJob::heartbeatKey($job->uuid)))->toBeFalse();
})->with([false, true]);

// ──────────────────────────────────────────────────────────────────────────────
// Failure and notifying
// ──────────────────────────────────────────────────────────────────────────────

it('notifies a failure exactly once, except for a redelivery of a still running export', function (Closure $exception, bool $heartbeat, int $expected): void {
    $job = qexJob(qexUser('ayse'));

    if ($heartbeat) {
        Cache::put(ExportDatatableJob::heartbeatKey($job->uuid), true, 120);
    }

    $job->failed($exception());

    expect(qexNotifications())->toHaveCount($expected);

    if ($expected === 1) {
        expect(qexNotifications()[0])->toMatchArray(['title' => 'The export failed', 'severity' => 'danger'])
            ->not->toHaveKey('url');
    }
})->with([
    'real error' => [fn () => new RuntimeException('boom'), false, 1],
    'real error, fresh heartbeat' => [fn () => new RuntimeException('boom'), true, 1],
    'timeout, fresh heartbeat' => [fn () => new TimeoutExceededException('late'), true, 1],
    'max attempts, fresh heartbeat' => [fn () => new MaxAttemptsExceededException('again'), true, 0],
    'max attempts, no heartbeat' => [fn () => new MaxAttemptsExceededException('again'), false, 1],
]);

it('sends the failed notification when a dispatched export throws', function (): void {
    $ayse = qexUser('ayse');
    QexSeen::$throw = true;

    expect(fn () => ExportDatatableJob::dispatchSync('qex-items', $ayse->id, (string) Str::uuid(), 'en', []))
        ->toThrow(RuntimeException::class, 'source failed');

    expect(array_column(qexNotifications(), 'severity'))->toBe(['danger']);
});

it('keeps the ready notification and sends no failed one when the broadcast channel throws', function (): void {
    $ayse = qexUser('ayse');
    qexItem($ayse, 'one');
    config(['broadcasting.default' => 'reverb']);
    ExceptionsFacade::fake();

    $attempts = 0;
    Notification::extend('broadcast', function () use (&$attempts): object {
        return new class($attempts)
        {
            public function __construct(private int &$attempts) {}

            public function send(object $notifiable, object $notification): void
            {
                $this->attempts++;

                throw new RuntimeException('broadcaster down');
            }
        };
    });

    ExportDatatableJob::dispatch('qex-items', $ayse->id, (string) Str::uuid(), 'en', []);

    expect($attempts)->toBe(1)
        ->and(array_column(qexNotifications(), 'severity'))->toBe(['success'])
        ->and(Storage::disk('exports')->allFiles())->toHaveCount(1);
    ExceptionsFacade::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'broadcaster down');
});

// ──────────────────────────────────────────────────────────────────────────────
// Download
// ──────────────────────────────────────────────────────────────────────────────

/** @return array{0: QueuedExportTestUser, 1: string} owner and the download url */
function qexFinishedExport(): array
{
    $ayse = qexUser('ayse');
    qexItem($ayse, 'secret-row');
    qexRun(qexJob($ayse));

    return [$ayse, qexNotifications()[0]['url']];
}

it('gives the owner the CSV with no-store and nosniff', function (): void {
    [$ayse, $url] = qexFinishedExport();

    $response = $this->actingAs($ayse)->get($url)->assertOk();

    expect($response->streamedContent())->toContain('secret-row')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Type'))->toStartWith('text/csv')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('qex-items-');
});

it('answers 404 to another user holding the same permission', function (): void {
    [, $url] = qexFinishedExport();

    $this->actingAs(qexUser('bob'))->getJson($url)->assertNotFound();
});

it('refuses a guest and an owner who lost the permission', function (): void {
    [$ayse, $url] = qexFinishedExport();

    $this->getJson($url)->assertUnauthorized();

    $ayse->removeRole('exporter');

    $this->actingAs($ayse)->getJson($url)->assertForbidden();
});

it('answers 404 for an expired file', function (): void {
    [$ayse, $url] = qexFinishedExport();
    $disk = Storage::disk('exports');
    touch($disk->path($disk->allFiles()[0]), time() - 25 * 3600);

    $this->actingAs($ayse)->getJson($url)->assertNotFound();
});

// ──────────────────────────────────────────────────────────────────────────────
// Source contract
// ──────────────────────────────────────────────────────────────────────────────

it('registers the users table with users.export', function (): void {
    expect(DatatableExports::get('users')['permission'])->toBe('users.export');
});

it('declares both route names as package routes without a resource permission', function (): void {
    foreach (['datatable-exports.start', 'datatable-exports.download'] as $name) {
        expect(Route::has($name))->toBeTrue()
            ->and(CheckResourcePermission::PACKAGE_UNRESTRICTED_ROUTES)->toContain($name);
    }
});

it('refuses to start an export while impersonating, but not to download one', function (): void {
    // A guest with the session key: the block applies without the middleware
    // looking up the operator (which needs App\Models\User).
    $run = function (string $routeName): string {
        $session = app('session')->driver('array');
        $session->put(ImpersonationSession::IMPERSONATOR_ID, 1);
        app()->instance('session.store', $session);

        $request = Request::create('/datatable-exports/users', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->setLaravelSession($session);
        $route = new Illuminate\Routing\Route(['POST'], '/datatable-exports/users', ['as' => $routeName]);
        $request->setRouteResolver(fn () => $route);

        return (new PreventDuringImpersonation)->handle($request, fn () => response('passed'))->getContent();
    };

    config(['session.driver' => 'array']);

    expect(fn () => $run('datatable-exports.start'))->toThrow(ApiException::class)
        ->and($run('datatable-exports.download'))->toBe('passed');
});
