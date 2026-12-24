<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Domain\Shared\Services\DefinitionService;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Http\Responses\DatatableQueryBuilder;
use Spatie\QueryBuilder\Exceptions\InvalidFilterQuery;
use Spatie\QueryBuilder\Exceptions\InvalidSortQuery;
use Spatie\QueryBuilder\QueryBuilderRequest;

/*
|--------------------------------------------------------------------------
| DatatableQueryBuilder::export() — CSV çekirdeği
|--------------------------------------------------------------------------
|
| BOM + başlık, filtre/arama/sıralama, PK tie-break, sütun seçimi, ayraç,
| formül koruması, tarih/definition normalizasyonu, satır limiti, audit.
| activity_log tablosu SettingsAuditTest'teki gibi inline kurulur.
|
*/

class DatatableExportTestUser extends Model
{
    protected $table = 'users';

    protected $guarded = [];
}

beforeEach(function (): void {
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
});

afterEach(function (): void {
    Schema::dropIfExists('activity_log');
    Cache::forget(DefinitionService::CACHE_KEY);
});

function dtxUser(string $name, array $extra = []): DatatableExportTestUser
{
    return DatatableExportTestUser::query()->create($extra + [
        'name' => $name,
        'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
        'password' => 'x',
    ]);
}

function dtxBuilder(): DatatableQueryBuilder
{
    return DatatableQueryBuilder::for(DatatableExportTestUser::class)
        ->searchable(['name'])
        ->filterable(['email'])
        ->sortable(['id', 'name'])
        ->columns(['name', 'email', ['key' => 'created_at', 'visible' => false]]);
}

/** Swap in a GET request so Spatie (query bag) and request() both see the params. */
function dtxRequest(array $query): void
{
    app()->instance('request', Request::create('/', 'GET', $query));
    app()->bind(
        QueryBuilderRequest::class,
        fn (): QueryBuilderRequest => QueryBuilderRequest::fromRequest(request()),
    );
}

/** @return string raw streamed body */
function dtxBody(DatatableQueryBuilder $builder, string $basename = 'users'): string
{
    $response = $builder->export($basename);

    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

/** @return list<list<string|null>> parsed rows (BOM stripped) */
function dtxRows(string $body, string $delimiter = ','): array
{
    $body = preg_replace('/^\xEF\xBB\xBF/', '', $body);
    $rows = [];

    foreach (array_filter(explode("\n", $body), fn ($l) => $l !== '') as $line) {
        $rows[] = str_getcsv($line, $delimiter, '"', '');
    }

    return $rows;
}

it('writes a BOM, then the header row, then the data', function (): void {
    dtxUser('Ayse');

    $body = dtxBody(dtxBuilder());

    expect(str_starts_with($body, "\xEF\xBB\xBF"))->toBeTrue();

    $rows = dtxRows($body);
    expect($rows[0])->toBe(['ID', 'Name', 'Email']);
    expect($rows[1][1])->toBe('Ayse');
});

it('respects filter, search and sort', function (): void {
    dtxUser('Bob One');
    dtxUser('Bob Two');
    dtxUser('Carl');

    dtxRequest(['filter' => ['search' => 'Bob'], 'sort' => '-name']);
    $rows = dtxRows(dtxBody(dtxBuilder()));

    expect(array_column(array_slice($rows, 1), 1))->toBe(['Bob Two', 'Bob One']);

    dtxRequest(['filter' => ['email' => 'carl@example.test'], 'sort' => 'name']);
    $rows = dtxRows(dtxBody(dtxBuilder()));

    expect(array_column(array_slice($rows, 1), 1))->toBe(['Carl']);
});

it('orders rows with an identical created_at deterministically by primary key, without gaps or duplicates', function (): void {
    $at = now()->startOfSecond();
    $ids = [];
    for ($i = 1; $i <= 7; $i++) {
        $ids[] = dtxUser("User {$i}", ['created_at' => $at, 'updated_at' => $at])->id;
    }

    // default sort is -created_at (all equal) → tie-break by id ascending
    $rows = dtxRows(dtxBody(dtxBuilder()));
    $exported = array_map('intval', array_column(array_slice($rows, 1), 0));

    expect($exported)->toBe($ids)->and(array_unique($exported))->toHaveCount(7);
});

it('freezes the exported set when export() runs, so later writes cannot shift rows', function (): void {
    $at = now()->startOfSecond();
    $first = dtxUser('First', ['created_at' => $at->copy()->subMinute()]);
    $second = dtxUser('Second', ['created_at' => $at->copy()->subMinutes(2)]);
    $third = dtxUser('Third', ['created_at' => $at->copy()->subMinutes(3)]);

    $response = dtxBuilder()->export('users');

    // Between the key-list read and the stream: a newer row arrives, one row goes.
    dtxUser('Newcomer', ['created_at' => $at]);
    $second->delete();

    ob_start();
    $response->sendContent();
    $rows = dtxRows((string) ob_get_clean());

    expect(array_map('intval', array_column(array_slice($rows, 1), 0)))->toBe([$first->id, $third->id]);
});

it('puts id first, honours columns= order, drops unknown keys', function (): void {
    dtxUser('Ayse');

    request()->merge(['columns' => 'email,bogus,name,password']);
    $rows = dtxRows(dtxBody(dtxBuilder()));

    expect($rows[0])->toBe(['ID', 'Email', 'Name']);
    expect($rows[1])->toHaveCount(3);
});

it('exports only default-visible columns when no columns param is sent', function (): void {
    dtxUser('Ayse');

    $rows = dtxRows(dtxBody(dtxBuilder()));

    expect($rows[0])->toBe(['ID', 'Name', 'Email']);
});

it('uses the configured delimiter', function (): void {
    dtxUser('Ayse');
    config(['starter-kit.datatable.export_delimiter' => ';']);

    $body = dtxBody(dtxBuilder());
    $rows = dtxRows($body, ';');

    expect($rows[0])->toBe(['ID', 'Name', 'Email']);
    expect(explode("\n", $body)[1])->toContain(';');
});

it('neutralises formula-looking cells but leaves numbers alone', function (): void {
    dtxUser('=cmd|calc');
    dtxUser('@x');
    dtxUser('-5');

    request()->merge(['sort' => 'id']);
    $rows = dtxRows(dtxBody(dtxBuilder()));
    $names = array_column(array_slice($rows, 1), 1);

    expect($names)->toBe(["'=cmd|calc", "'@x", '-5']);
});

it('reformats ISO dates', function (): void {
    dtxUser('Ayse', ['created_at' => '2026-03-04 05:06:07']);

    request()->merge(['columns' => 'created_at']);
    $rows = dtxRows(dtxBody(dtxBuilder()));

    expect($rows[1][1])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/')
        ->and($rows[1][1])->not->toContain('T');
});

it('maps definition columns to their label', function (): void {
    dtxUser('Ayse');
    app()->setLocale('en');
    Cache::put(DefinitionService::CACHE_KEY, ['en' => ['kind' => [
        ['value' => 'Ayse', 'label' => 'Mapped Label'],
    ]]], 3600);

    $builder = DatatableQueryBuilder::for(DatatableExportTestUser::class)
        ->sortable(['id'])
        ->columns([['key' => 'name', 'definition' => 'kind']]);

    $rows = dtxRows(dtxBody($builder));

    expect($rows[1][1])->toBe('Mapped Label');
});

it('rejects an export above the row cap with a 422', function (): void {
    dtxUser('A');
    dtxUser('B');
    dtxUser('C');
    config(['starter-kit.datatable.export_max_rows' => 2]);

    try {
        dtxBuilder()->export('users');
        $this->fail('Expected ApiException');
    } catch (ApiException $e) {
        expect($e->getStatusCode())->toBe(422);
    }

    expect(DB::table('activity_log')->count())->toBe(0);
});

it('throws a LogicException when columns() is not configured', function (): void {
    DatatableQueryBuilder::for(DatatableExportTestUser::class)->export('users');
})->throws(LogicException::class);

it('exposes export_max_rows in the response payload', function (): void {
    config(['starter-kit.datatable.export_max_rows' => 123]);

    $json = dtxBuilder()->response()->toResponse(request())->getData(true);

    expect($json['data']['export_max_rows'])->toBe(123);
});

it('writes one audit activity row with rows and resource', function (): void {
    dtxUser('A');
    dtxUser('B');

    dtxBody(dtxBuilder(), 'users');

    expect(DB::table('activity_log')->count())->toBe(1);

    $row = DB::table('activity_log')->first();
    $props = json_decode($row->properties, true);

    expect($row->log_name)->toBe('audit')
        ->and($row->event)->toBe('export')
        ->and($props['rows'])->toBe(2)
        ->and($props['resource'])->toBe('users');
});

/*
| exportTo() / assertQueueable() — kuyruklu export'un çekirdeği
*/

/** @return array{0: string, 1: int} written bytes and the returned row count */
function dtxStream(DatatableQueryBuilder $builder, ?Closure $afterChunk = null): array
{
    $stream = fopen('php://memory', 'w+');
    $count = $builder->exportTo($stream, 'users', $afterChunk);

    // Fails when exportTo() closed the caller's stream.
    rewind($stream);
    $body = (string) stream_get_contents($stream);
    fclose($stream);

    return [$body, $count];
}

function dtxBulk(int $count): void
{
    $rows = array_map(fn (int $i): array => [
        'name' => "Bulk {$i}",
        'email' => "bulk{$i}@example.test",
        'password' => 'x',
    ], range(1, $count));

    foreach (array_chunk($rows, 200) as $chunk) {
        DatatableExportTestUser::query()->insert($chunk);
    }
}

it('writes the same bytes to a stream as export() sends for the same request', function (): void {
    dtxUser('Bob, "One"');
    dtxUser('Bob Two');
    dtxUser('=Bob');
    dtxUser('Carl');
    config(['starter-kit.datatable.export_delimiter' => ';']);
    dtxRequest(['filter' => ['search' => 'Bob'], 'sort' => '-name', 'columns' => 'created_at,name']);

    [$body, $count] = dtxStream(dtxBuilder());

    expect($body)->toBe(dtxBody(dtxBuilder()))
        ->and($count)->toBe(3)
        ->and(dtxRows($body, ';'))->toHaveCount(4)
        ->and(dtxRows($body, ';')[0])->toBe(['ID', 'Created At', 'Name']);
});

it('returns the rows it wrote, not the ones deleted while it was running', function (): void {
    dtxBulk(502);

    [$body, $count] = dtxStream(
        dtxBuilder(),
        fn () => DatatableExportTestUser::query()->orderByDesc('id')->limit(1)->delete(),
    );

    // One of the two rows of the second chunk is gone before it is read.
    expect($count)->toBe(501)->and(dtxRows($body))->toHaveCount(502);
});

it('accepts a queued export above export_max_rows', function (): void {
    dtxUser('A');
    dtxUser('B');
    dtxUser('C');
    config(['starter-kit.datatable.export_max_rows' => 2]);

    dtxBuilder()->assertQueueable();
    [$body, $count] = dtxStream(dtxBuilder());

    expect($count)->toBe(3)->and(dtxRows($body))->toHaveCount(4);
});

it('refuses a queued export above export_queued_max_rows, without an audit entry', function (Closure $run): void {
    dtxUser('A');
    dtxUser('B');
    dtxUser('C');
    config(['starter-kit.datatable.export_queued_max_rows' => 2]);

    try {
        $run();
        $this->fail('Expected ApiException');
    } catch (ApiException $e) {
        expect($e->getStatusCode())->toBe(422)
            ->and($e->getMessage())->toBe(__('sk-datatable.export_limit_exceeded', ['max' => 2]));
    }

    expect(DB::table('activity_log')->count())->toBe(0);
})->with([
    'exportTo()' => [fn () => dtxStream(dtxBuilder())],
    'assertQueueable()' => [fn () => dtxBuilder()->assertQueueable()],
]);

it('counts only the filtered rows in assertQueueable() and writes no audit entry', function (): void {
    dtxUser('Bob One');
    dtxUser('Bob Two');
    dtxUser('Carl');
    config(['starter-kit.datatable.export_queued_max_rows' => 2]);
    dtxRequest(['filter' => ['search' => 'Bob'], 'sort' => 'name']);

    dtxBuilder()->assertQueueable();

    expect(DB::table('activity_log')->count())->toBe(0);
});

it('rejects an invalid filter or sort in assertQueueable()', function (array $query, string $exception): void {
    dtxRequest($query);

    expect(fn () => dtxBuilder()->assertQueueable())->toThrow($exception);
})->with([
    'filter' => [['filter' => ['password' => 'x']], InvalidFilterQuery::class],
    'sort' => [['sort' => 'password'], InvalidSortQuery::class],
]);

it('runs afterChunk once per 500-row chunk, and never for an empty set', function (int $rows, int $calls): void {
    if ($rows > 0) {
        dtxBulk($rows);
    }

    $seen = 0;
    [$body, $count] = dtxStream(dtxBuilder(), function () use (&$seen): void {
        $seen++;
    });

    expect($seen)->toBe($calls)
        ->and($count)->toBe($rows)
        ->and(dtxRows($body))->toHaveCount($rows + 1);
})->with([
    'empty' => [0, 0],
    'exactly one chunk' => [500, 1],
    'two full chunks and a rest' => [1001, 3],
]);

it('marks only the queued export in the audit entry', function (): void {
    dtxUser('A');

    dtxBody(dtxBuilder());
    dtxStream(dtxBuilder());

    [$direct, $queued] = DB::table('activity_log')->orderBy('id')->pluck('properties')
        ->map(fn (string $json): array => json_decode($json, true))->all();

    expect($direct)->toBe(['resource' => 'users', 'rows' => 1, 'filters' => [], 'columns' => ['id', 'name', 'email']])
        ->and($queued)->toBe($direct + ['queued' => true]);
});

it('exposes export_queued_max_rows in the response payload, 100000 when unset', function (): void {
    config(['starter-kit.datatable.export_queued_max_rows' => 456]);
    expect(dtxBuilder()->response()->toResponse(request())->getData(true)['data']['export_queued_max_rows'])->toBe(456);

    config(['starter-kit.datatable.export_queued_max_rows' => null]);
    expect(dtxBuilder()->response()->toResponse(request())->getData(true)['data']['export_queued_max_rows'])->toBe(100000);
});
