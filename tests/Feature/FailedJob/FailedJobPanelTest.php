<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Failed jobs — the endpoints of Settings > Failed jobs
|--------------------------------------------------------------------------
|
| Real vendor routes, spatie's role middleware, the framework's own failed job
| provider and `queue:retry`, and a real `database` queue. No Queue::fake(): the
| question is whether a job survives.
|
*/

use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Configuration\Exceptions as ExceptionConfiguration;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Lvntr\StarterKit\Domain\FailedJob\FailedJobRetrier;
use Lvntr\StarterKit\Domain\FailedJob\FailedJobs;
use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;
use Lvntr\StarterKit\Exceptions\ApiExceptionHandler;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Models\Role;
use Spatie\QueryBuilder\QueryBuilderRequest;

require_once dirname(__DIR__).'/Passkeys/PasskeyHttpTestCase.php';

uses(PasskeyHttpTestCase::class);

const FJP_URL = '/settings/failed-jobs';

const FJP_ROW = ['id', 'name', 'connection', 'queue', 'failed_at', 'error', 'can_retry'];

class FjpJob implements ShouldQueue
{
    use Queueable;

    /** @var list<string> */
    public static array $ran = [];

    public function __construct(public string $value = 'sentinel-payload') {}

    public function handle(): void
    {
        self::$ran[] = $this->value;
    }
}

class FjpPassThrough
{
    public function handle(mixed $request, Closure $next): mixed
    {
        return $next($request);
    }
}

function fjpUser(string $role): User
{
    $user = User::withoutEvents(fn (): User => User::query()->create([
        'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => "{$role}@failed-job.test", 'password' => 'x', 'status' => 'active',
    ]));
    $user->forceFill(['email_verified_at' => now()])->saveQuietly();
    Role::findOrCreate($role, 'web');

    return $user->assignRole($role)->refresh();
}

/** Points the app at one of the two database drivers, with the table that driver writes. */
function fjpDriver(string $driver): void
{
    config([
        'queue.failed' => ['driver' => $driver, 'database' => 'testing', 'table' => 'failed_jobs'],
    ]);
    app()->forgetInstance('queue.failer');

    Schema::dropIfExists('failed_jobs');
    Schema::create('failed_jobs', function (Blueprint $table) use ($driver): void {
        $table->id();

        if ($driver === 'database-uuids') {
            $table->string('uuid')->unique();
        }

        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });
}

/** Fails a job the way a worker does: its real payload goes through the framework's provider. */
function fjpFail(string $connection = 'database', string $queue = 'default', ?Throwable $exception = null): int
{
    app('queue')->connection('database')->push(new FjpJob);
    $pushed = DB::table('jobs')->latest('id')->first();
    DB::table('jobs')->where('id', $pushed->id)->delete();

    app('queue.failer')->log($connection, $queue, $pushed->payload, $exception ?? new RuntimeException('boom'));

    return (int) DB::table('failed_jobs')->max('id');
}

/** @return list<int> */
function fjpIds(): array
{
    return DB::table('failed_jobs')->orderBy('id')->pluck('id')->all();
}

/** @return list<array{event: string, description: string, properties: array<string, mixed>}> */
function fjpAudit(): array
{
    return DB::table('activity_log')->where('log_name', 'audit')->orderBy('id')->get()
        ->map(fn (object $row): array => [
            'event' => $row->event,
            'description' => $row->description,
            'properties' => json_decode($row->properties, true),
        ])->all();
}

beforeEach(function (): void {
    config([
        'queue.connections.database' => ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
        'queue.connections.sync' => ['driver' => 'sync'],
    ]);

    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    fjpDriver('database-uuids');
    FjpJob::$ran = [];

    // Spatie's own provider is not loaded here.
    app()->bind(QueryBuilderRequest::class, fn (): QueryBuilderRequest => QueryBuilderRequest::fromRequest(request()));

    // Both come from Bootstrap in a consumer app.
    app('router')->aliasMiddleware('role', RoleMiddleware::class);
    ApiExceptionHandler::register(new ExceptionConfiguration(app(ExceptionHandler::class)));

    $this->admin = fjpUser('system_admin');
    $this->actingAs($this->admin);
});

it('lets nobody but system_admin in', function (string $method, string $path): void {
    $uri = FJP_URL.str_replace('{job}', (string) fjpFail(), $path);
    $before = DB::table('failed_jobs')->get()->all();

    $this->actingAs(fjpUser('admin'));
    $this->json($method, $uri, ['up_to' => 99])->assertForbidden();

    // The controller holds on its own when an override stub drops the role from the route.
    app('router')->aliasMiddleware('role', FjpPassThrough::class);
    $this->json($method, $uri, ['up_to' => 99])->assertForbidden();

    // Refused for the role, not with a query error, also where the table is missing.
    Schema::rename('failed_jobs', 'failed_jobs_away');
    $this->json($method, $uri, ['up_to' => 99])->assertForbidden();
    Schema::rename('failed_jobs_away', 'failed_jobs');

    auth()->logout();
    $this->json($method, $uri, ['up_to' => 99])->assertUnauthorized();

    expect(DB::table('failed_jobs')->get()->all())->toEqual($before)
        ->and(DB::table('jobs')->count())->toBe(0);
})->with('fjp routes');

dataset('fjp routes', [
    ['GET', '/summary'],
    ['GET', '/dt'],
    ['GET', '/{job}'],
    ['POST', '/{job}/retry'],
    ['DELETE', '/{job}'],
    ['POST', '/retry-all'],
    ['DELETE', ''],
]);

it('gives the reason instead of a query error when failed jobs are not in a table', function (string $method, string $path, ?string $driver, string $reason): void {
    config(['queue.failed.driver' => $driver]);
    Schema::drop('failed_jobs');

    $response = $this->json($method, FJP_URL.str_replace('{job}', '1', $path), ['up_to' => 99]);

    if ($path === '/summary') {
        $response->assertOk();
        expect($response->json('data'))->toMatchArray(['total' => 0, 'up_to' => 0, 'queues' => []])
            ->and($response->json('data.unavailable_reason'))->toContain($reason);

        return;
    }

    expect($response->assertUnprocessable()->json('message'))->toContain($reason);
})->with('fjp routes')->with([
    'missing table' => ['database-uuids', 'failed_jobs'],
    'file driver' => ['file', '"file"'],
    'no driver' => [null, '"null"'],
]);

it('does not look at the default queue: a Redis queue writes its failed jobs here too', function (): void {
    config(['queue.default' => 'redis', 'queue.connections.redis' => ['driver' => 'redis']]);
    fjpFail('redis');
    // Unlike the database driver, Redis keeps the counter in the payload.
    $payload = json_decode(DB::table('failed_jobs')->value('payload'), true);
    DB::table('failed_jobs')->update(['payload' => json_encode([...$payload, 'attempts' => 1])]);

    $this->getJson(FJP_URL.'/summary')->assertOk()->assertJsonPath('data.unavailable_reason', null)->assertJsonPath('data.total', 1);
    $this->getJson(FJP_URL.'/dt')->assertOk()->assertJsonPath('data.data.0.can_retry', true);
});

it('lists newest first, filters by queue and never sends the payload', function (string $driver): void {
    fjpDriver($driver);
    $first = fjpFail(queue: 'mails', exception: new RuntimeException("Cannot reach ada@example.com\nsecond line"));
    $second = fjpFail('sync');

    $summary = $this->getJson(FJP_URL.'/summary')->assertOk();
    $table = $this->getJson(FJP_URL.'/dt')->assertOk();
    $filtered = $this->getJson(FJP_URL.'/dt?filter[queue]=mails')->assertOk();
    $detail = $this->getJson(FJP_URL."/{$first}")->assertOk();

    expect($summary->json('data'))->toBe(['unavailable_reason' => null, 'total' => 2, 'up_to' => $second, 'queues' => ['default', 'mails']])
        ->and(array_column($table->json('data.data'), 'id'))->toBe([$second, $first])
        ->and(array_column($table->json('data.data'), 'can_retry'))->toBe([false, true])
        ->and(array_keys($table->json('data.data.0')))->toBe(FJP_ROW)
        ->and(array_column($filtered->json('data.data'), 'id'))->toBe([$first])
        ->and($filtered->json('data.data.0'))->toMatchArray(['name' => FjpJob::class, 'connection' => 'database', 'queue' => 'mails'])
        ->and($filtered->json('data.data.0.error'))->toBe('RuntimeException: Cannot reach a***@example.com')
        ->and($filtered->json('data.data.0.failed_at'))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/')
        ->and(array_keys($detail->json('data')))->toBe([...FJP_ROW, 'exception'])
        ->and($detail->json('data.exception'))->toContain('a***@example.com', 'second line', 'Stack trace:')
        ->not->toContain('ada@example.com');

    foreach ([$summary, $table, $filtered, $detail] as $answer) {
        expect($answer->getContent())->not->toContain('sentinel-payload')->not->toContain('"payload"');
    }

    $this->getJson(FJP_URL.'/999')->assertNotFound();
    $this->getJson(FJP_URL.'/'.str_repeat('9', 30))->assertNotFound();
})->with(['database-uuids', 'database']);

it('masks an address the length limit would cut in half', function (): void {
    $id = fjpFail();
    DB::table('failed_jobs')->update(['exception' => str_repeat('x', 290).' ada.lovelace@example.com '.str_repeat('y', 30000)]);

    $data = $this->getJson(FJP_URL."/{$id}")->assertOk()->json('data');

    expect($data['error'])->toEndWith(' a***@exam')->toHaveLength(300)
        ->and($data['exception'])->toHaveLength(20000)->not->toContain('lovelace');
});

it('shows a fallback name for a payload it cannot read, and does not retry it', function (string $payload): void {
    $id = fjpFail();
    DB::table('failed_jobs')->update(['payload' => $payload]);

    $this->getJson(FJP_URL.'/dt')->assertOk()
        ->assertJsonPath('data.data.0.name', __('sk-failed-jobs.unknown_job'))
        ->assertJsonPath('data.data.0.can_retry', false);

    // queue:retry would push `null` and delete the row.
    $this->postJson(FJP_URL."/{$id}/retry")->assertUnprocessable();
    $this->postJson(FJP_URL.'/retry-all', ['up_to' => $id])->assertOk()
        ->assertJsonPath('data', ['retried' => 0, 'skipped' => 1, 'remaining' => 0, 'stopped_by' => null]);

    expect(fjpIds())->toBe([$id])->and(DB::table('jobs')->count())->toBe(0);
})->with(['not json', '"text"', '{"displayName":["x"]}', '']);

it('puts a job back on its queue, where a worker runs it', function (string $driver): void {
    fjpDriver($driver);
    $other = fjpFail();
    $id = fjpFail(queue: 'mails');

    $response = $this->postJson(FJP_URL."/{$id}/retry")->assertOk();

    expect(DB::table('jobs')->pluck('queue')->all())->toBe(['mails'])
        ->and(fjpIds())->toBe([$other])
        ->and($response->getContent())->not->toContain('sentinel-payload')
        ->and(fjpAudit())->toBe([[
            'event' => 'updated', 'description' => 'Failed job retried', 'properties' => ['name' => FjpJob::class, 'queue' => 'mails'],
        ]]);

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'mails', '--once' => true]);
    expect(FjpJob::$ran)->toBe(['sentinel-payload']);

    // The second click: the row is gone and nothing is queued again.
    $this->postJson(FJP_URL."/{$id}/retry")->assertNotFound();
    expect(DB::table('jobs')->count())->toBe(0)->and(fjpAudit())->toHaveCount(1);
})->with(['database-uuids', 'database']);

it('refuses a retry that would lose the job', function (string $connection): void {
    config(['queue.connections' => [
        ...config('queue.connections'),
        'deferred' => ['driver' => 'deferred'],
        'background' => ['driver' => 'background'],
        'nowhere' => ['driver' => 'null'],
        // Its last member swallows the job when the first one is down.
        'failover' => ['driver' => 'failover', 'connections' => ['database', 'deferred']],
        'loop' => ['driver' => 'failover', 'connections' => ['loop']],
    ]]);
    $id = fjpFail($connection);

    $this->getJson(FJP_URL.'/dt')->assertOk()->assertJsonPath('data.data.0.can_retry', false);
    $this->postJson(FJP_URL."/{$id}/retry")->assertUnprocessable()
        ->assertJsonPath('message', __('sk-failed-jobs.errors.connection_not_retryable', ['connection' => $connection]));

    expect(fjpIds())->toBe([$id])->and(fjpAudit())->toBe([]);
})->with(['sync', 'deferred', 'background', 'nowhere', 'null', 'failover', 'loop', 'removed-connection']);

it('retries through a failover connection whose members all keep jobs', function (): void {
    config([
        'queue.connections.second' => config('queue.connections.database'),
        'queue.connections.failover' => ['driver' => 'failover', 'connections' => ['database', 'second']],
    ]);

    $this->postJson(FJP_URL.'/'.fjpFail('failover').'/retry')->assertOk();

    expect(DB::table('jobs')->count())->toBe(1)->and(fjpIds())->toBe([]);
});

it('refuses a payload whose attempts Redis could not count', function (array $connection): void {
    config(['queue.connections.moved' => $connection, 'queue.connections.redis' => ['driver' => 'redis']]);
    $id = fjpFail('moved');

    // The database driver keeps no counter in the payload.
    $this->postJson(FJP_URL."/{$id}/retry")->assertUnprocessable()
        ->assertJsonPath('message', __('sk-failed-jobs.errors.payload_other_driver', ['connection' => 'moved']));

    $payload = json_decode(DB::table('failed_jobs')->value('payload'), true);
    DB::table('failed_jobs')->update(['payload' => json_encode([...$payload, 'attempts' => 3])]);
    $this->getJson(FJP_URL.'/dt')->assertOk()->assertJsonPath('data.data.0.can_retry', true);
})->with([
    'redis' => [['driver' => 'redis']],
    'failover onto redis' => [['driver' => 'failover', 'connections' => ['database', 'redis']]],
]);

it('does not queue a job twice when a replica still shows it', function (): void {
    $id = fjpFail();
    config(['database.connections.failed' => config('database.connections.testing'), 'queue.failed.database' => 'failed']);
    app()->forgetInstance('queue.failer');
    $replica = new PDO('sqlite::memory:');
    $replica->exec(DB::scalar("select sql from sqlite_master where name = 'failed_jobs'"));
    $row = (array) DB::table('failed_jobs')->first();
    $replica->prepare('insert into failed_jobs ('.implode(',', array_keys($row)).') values ('.rtrim(str_repeat('?,', count($row)), ',').')')
        ->execute(array_values($row));
    DB::connection('failed')->setPdo(DB::connection()->getPdo())->setReadPdo($replica);

    $this->postJson(FJP_URL."/{$id}/retry")->assertOk();
    $this->postJson(FJP_URL."/{$id}/retry")->assertNotFound();
    $this->deleteJson(FJP_URL."/{$id}")->assertNotFound();

    expect(DB::table('jobs')->count())->toBe(1)->and(fjpIds())->toBe([]);
});

it('keeps the row when the push throws, and says why without the payload', function (): void {
    $id = fjpFail();
    Schema::drop('jobs');
    $reported = [];
    app(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reported): bool {
        $reported[] = $e->getMessage();

        return false;
    });

    $response = $this->postJson(FJP_URL."/{$id}/retry")->assertStatus(503);

    expect($response->json('message'))->toContain('no such table')
        ->and($response->getContent())->not->toContain('sentinel-payload')->not->toContain('insert into')
        ->and($reported)->toHaveCount(1)
        ->and($reported[0])->toContain('no such table')->not->toContain('sentinel-payload')
        ->and(fjpIds())->toBe([$id])
        ->and(fjpAudit())->toBe([]);
});

it('masks the reason of a failed push', function (): void {
    $id = fjpFail('broken');
    app('queue')->extend('broken', fn () => throw new RuntimeException('login failed for ada@example.com'));
    config(['queue.connections.broken' => ['driver' => 'broken']]);

    $response = $this->postJson(FJP_URL."/{$id}/retry")->assertStatus(503);

    expect($response->json('message'))->toContain('a***@example.com')
        ->and($response->getContent())->not->toContain('ada@example.com')
        ->and(fjpIds())->toBe([$id]);
});

it('does nothing while another retry holds the lock', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $id = fjpFail();
    $lock = Cache::lock((new ReflectionClassConstant(FailedJobs::class, 'LOCK_KEY'))->getValue(), 60);
    expect($lock->get())->toBeTrue();

    $this->postJson(FJP_URL."/{$id}/retry")->assertConflict();
    $this->deleteJson(FJP_URL."/{$id}")->assertConflict();
    expect(fjpIds())->toBe([$id])->and(DB::table('jobs')->count())->toBe(0);

    $lock->release();
    $this->postJson(FJP_URL."/{$id}/retry")->assertOk();
});

it('retries all up to the id the admin saw and leaves the rest', function (): void {
    $sync = fjpFail('sync');
    fjpFail();
    $upTo = fjpFail(queue: 'mails');
    $later = fjpFail();

    $this->postJson(FJP_URL.'/retry-all', ['up_to' => $upTo])->assertOk()
        ->assertJsonPath('data', ['retried' => 2, 'skipped' => 1, 'remaining' => 0, 'stopped_by' => null]);

    expect(fjpIds())->toBe([$sync, $later])
        ->and(DB::table('jobs')->orderBy('id')->pluck('queue')->all())->toBe(['default', 'mails'])
        ->and(fjpAudit())->toBe([[
            'event' => 'updated', 'description' => 'Failed jobs retried', 'properties' => ['retried' => 2, 'skipped' => 1],
        ]]);
});

it('records the jobs it queued when the run breaks off', function (): void {
    fjpFail();
    $upTo = fjpFail();
    app()->instance(FailedJobRetrier::class, new class extends FailedJobRetrier
    {
        private int $calls = 0;

        public function retry(int $id): FailedJob
        {
            return ++$this->calls === 1 ? parent::retry($id) : throw new RuntimeException('cache down');
        }
    });

    $this->postJson(FJP_URL.'/retry-all', ['up_to' => $upTo])->assertServerError();

    expect(DB::table('jobs')->count())->toBe(1)
        ->and(fjpAudit())->toHaveCount(1)
        ->and(fjpAudit()[0]['properties'])->toBe(['retried' => 1, 'skipped' => 0]);
});

it('takes 500 jobs at a time, and old rows that cannot be retried do not use that up', function (): void {
    fjpFail('sync');
    fjpFail();
    $row = (array) DB::table('failed_jobs')->latest('id')->first();
    unset($row['id']);
    DB::table('failed_jobs')->insert(array_map(fn (int $i): array => [...$row, 'uuid' => "copy-{$i}"], range(1, 501)));
    $upTo = (int) DB::table('failed_jobs')->max('id');

    $this->postJson(FJP_URL.'/retry-all', ['up_to' => $upTo])->assertOk()
        ->assertJsonPath('data', ['retried' => 500, 'skipped' => 1, 'remaining' => 2, 'stopped_by' => null]);
    expect(DB::table('jobs')->count())->toBe(500);

    $this->postJson(FJP_URL.'/retry-all', ['up_to' => $upTo])->assertOk()
        ->assertJsonPath('data', ['retried' => 2, 'skipped' => 1, 'remaining' => 0, 'stopped_by' => null]);
});

it('stops retrying all at the first push that throws and says why', function (): void {
    config(['queue.connections.down' => [...config('queue.connections.database'), 'table' => 'missing_jobs']]);
    fjpFail();
    $down = fjpFail('down');
    $last = fjpFail();

    $response = $this->postJson(FJP_URL.'/retry-all', ['up_to' => $last])->assertOk()
        ->assertJsonPath('data.retried', 1)
        ->assertJsonPath('data.skipped', 0)
        ->assertJsonPath('data.remaining', 2);

    expect($response->json('data.stopped_by'))->toContain('missing_jobs')
        ->and($response->getContent())->not->toContain('sentinel-payload')
        ->and(fjpIds())->toBe([$down, $last])
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('deletes one job', function (string $driver): void {
    fjpDriver($driver);
    $kept = fjpFail();
    $id = fjpFail('sync', 'mails');

    $this->deleteJson(FJP_URL."/{$id}")->assertOk();
    $this->deleteJson(FJP_URL."/{$id}")->assertNotFound();

    expect(fjpIds())->toBe([$kept])
        ->and(fjpAudit())->toBe([[
            'event' => 'deleted', 'description' => 'Failed job deleted', 'properties' => ['name' => FjpJob::class, 'queue' => 'mails'],
        ]]);
})->with(['database-uuids', 'database']);

it('deletes all, but not a job that failed after the admin looked', function (): void {
    fjpFail();
    fjpFail('sync', 'mails');
    $upTo = $this->getJson(FJP_URL.'/summary')->json('data.up_to');
    $later = fjpFail();

    $this->deleteJson(FJP_URL, ['up_to' => $upTo])->assertOk()->assertJsonPath('data', ['deleted' => 2]);

    expect(fjpIds())->toBe([$later])
        ->and(fjpAudit())->toBe([['event' => 'deleted', 'description' => 'Failed jobs deleted', 'properties' => ['deleted' => 2]]]);
});

it('deletes more rows than fit in one chunk', function (): void {
    fjpFail();
    $row = (array) DB::table('failed_jobs')->first();
    unset($row['id']);

    foreach (array_chunk(range(1, 2100), 100) as $numbers) {
        DB::table('failed_jobs')->insert(array_map(fn (int $i): array => [...$row, 'uuid' => "copy-{$i}"], $numbers));
    }

    $this->deleteJson(FJP_URL, ['up_to' => 2050])->assertOk()->assertJsonPath('data', ['deleted' => 2050]);

    expect(fjpIds())->toHaveCount(51);
});

it('does nothing without the id the admin saw', function (string $method, string $path, array $body): void {
    $id = fjpFail();

    $this->json($method, FJP_URL.$path, $body)->assertUnprocessable()->assertJsonStructure(['errors' => ['up_to']]);

    expect(fjpIds())->toBe([$id])->and(DB::table('jobs')->count())->toBe(0);
})->with([['POST', '/retry-all'], ['DELETE', '']])->with([[[]], [['up_to' => null]], [['up_to' => 'all']]]);
