<?php

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\DatatableExport\DatatableExportNotification;
use Lvntr\StarterKit\Domain\DatatableExport\DatatableExportStore;
use Lvntr\StarterKit\Facades\DatatableExports;

/*
|--------------------------------------------------------------------------
| Queued CSV export — file store, registry, notification, purge command
|--------------------------------------------------------------------------
|
| The kit's own `users` source needs App\Models\User, which this suite must not
| load (see UserExportTest), so only its registration is asserted here.
|
| File ages come from the disk, not from the clock Carbon can fake: age a file
| with touch(), not with travel().
|
*/

class DatatableExportStoreTestUser extends Authenticatable
{
    protected $guarded = [];
}

beforeEach(function (): void {
    Storage::fake('exports');
    config([
        'starter-kit.datatable.export_disk' => 'exports',
        'starter-kit.datatable.export_retention_hours' => 24,
    ]);

    $this->store = new DatatableExportStore;
    $this->ayse = (new DatatableExportStoreTestUser)->forceFill(['id' => 1]);
    $this->mehmet = (new DatatableExportStoreTestUser)->forceFill(['id' => 2]);
    $this->uuid = (string) Str::uuid();
});

/** @return resource a stream left at its end, as the CSV writer leaves it */
function exportStream(string $contents = "id\n1\n")
{
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $contents);

    return $stream;
}

function ageExport(string $path, int $hours): void
{
    touch(Storage::disk('exports')->path($path), time() - $hours * 3600);
}

it('stores the whole stream privately and finds it for its owner', function (): void {
    $path = $this->store->put($this->ayse, 'users', $this->uuid, exportStream());

    expect($path)->toMatch('#^datatable-exports/[0-9a-f]{40}/users/'.$this->uuid.'/users-\d{4}-\d{2}-\d{2}_\d{6}\.csv$#')
        ->and($this->store->find($this->ayse, 'users', $this->uuid))->toBe($path)
        ->and(Storage::disk('exports')->get($path))->toBe("id\n1\n")
        ->and(Storage::disk('exports')->getVisibility($path))->toBe('private');
});

it('does not find the file for another user, key or id', function (): void {
    $path = $this->store->put($this->ayse, 'users', $this->uuid, exportStream());
    $owner = explode('/', $path)[1];

    expect($this->store->find($this->mehmet, 'users', $this->uuid))->toBeNull()
        ->and($this->store->find($this->ayse, 'orders', $this->uuid))->toBeNull()
        ->and($this->store->find($this->ayse, 'users', (string) Str::uuid()))->toBeNull()
        ->and($this->store->find($this->mehmet, "../{$owner}/users", $this->uuid))->toBeNull()
        ->and($this->store->find($this->mehmet, 'users', "../../{$owner}/users/{$this->uuid}"))->toBeNull();
});

it('refuses to store under a key that is not a plain path segment', function (): void {
    $this->store->put($this->ayse, '../users', $this->uuid, exportStream());
})->throws(InvalidArgumentException::class);

it('fails loudly when the disk refuses the write', function (): void {
    $path = $this->store->put($this->ayse, 'users', $this->uuid, exportStream());
    $folder = dirname($path, 2);
    Storage::disk('exports')->deleteDirectory($folder);
    Storage::disk('exports')->put($folder, 'a file where the folder should be');

    $this->store->put($this->ayse, 'users', $this->uuid, exportStream());
})->throws(RuntimeException::class);

it('does not find an expired file', function (): void {
    $path = $this->store->put($this->ayse, 'users', $this->uuid, exportStream());

    ageExport($path, 23);
    expect($this->store->find($this->ayse, 'users', $this->uuid))->toBe($path);

    ageExport($path, 25);
    expect($this->store->find($this->ayse, 'users', $this->uuid))->toBeNull();
});

it('purges only expired files below its own root and the folders they leave empty', function (): void {
    $disk = Storage::disk('exports');
    $expired = $this->store->put($this->ayse, 'users', $this->uuid, exportStream());
    $expiredAlone = $this->store->put($this->mehmet, 'users', $this->uuid, exportStream());
    $fresh = $this->store->put($this->ayse, 'users', (string) Str::uuid(), exportStream());

    ageExport($expired, 25);
    ageExport($expiredAlone, 25);

    foreach (['invoice.csv', 'datatable-exports-old/users.csv'] as $foreign) {
        $disk->put($foreign, 'x');
        ageExport($foreign, 1000);
    }

    $this->artisan('datatable:purge-exports')
        ->expectsOutputToContain('Purged 2 expired export file(s).')
        ->assertSuccessful();

    $disk->assertMissing([dirname($expired), explode('/users/', $expiredAlone)[0]]);
    $disk->assertExists([$fresh, 'invoice.csv', 'datatable-exports-old/users.csv', 'datatable-exports']);
    expect($this->store->purgeExpired())->toBe(0);
});

it('purges nothing when no export was ever stored', function (): void {
    expect($this->store->purgeExpired())->toBe(0);
});

it('registers the users table with its export permission', function (): void {
    expect(DatatableExports::get('users')['permission'])->toBe('users.export')
        ->and(DatatableExports::get('orders'))->toBeNull();

    DatatableExports::register('orders', 'orders.export', $source = static fn () => null);
    expect(DatatableExports::get('orders'))->toBe(['permission' => 'orders.export', 'source' => $source]);

    DatatableExports::forget('orders');
    expect(DatatableExports::get('orders'))->toBeNull();
});

it('rejects an export with an unsafe key or without a permission', function (string $key, string $permission): void {
    expect(fn () => DatatableExports::register($key, $permission, static fn () => null))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'slash' => ['a/b', 'x.export'],
    'trailing newline' => ["users\n", 'x.export'],
    'empty key' => ['', 'x.export'],
    'too long' => [str_repeat('a', 101), 'x.export'],
    'blank permission' => ['orders', ' '],
]);

it('links the ready notification to the download with a root-relative url', function (): void {
    Route::get('datatable-exports/{key}/{id}', static fn () => null)->name('datatable-exports.download');
    Route::getRoutes()->refreshNameLookups();
    config(['starter-kit.datatable.export_retention_hours' => 6]);

    $data = DatatableExportNotification::ready('users', $this->uuid, 12345)->toArray($this->ayse);

    expect($data)->toMatchArray([
        'title' => 'Your export is ready',
        'severity' => 'success',
        'url' => "/datatable-exports/users/{$this->uuid}",
        'download' => true,
    ])->and($data['body'])->toContain('12345')->toContain('6 hour');
});

it('sends the failed notification without a link', function (): void {
    expect(DatatableExportNotification::failed()->toArray($this->ayse))
        ->toHaveKeys(['title', 'body', 'icon', 'severity'])
        ->not->toHaveKeys(['url'])
        ->not->toHaveKeys(['download']);
});

it('broadcasts only when a real broadcaster is configured', function (?string $driver, array $channels): void {
    config(['broadcasting.default' => $driver]);

    expect(DatatableExportNotification::failed()->via($this->ayse))->toBe($channels);
})->with([
    [null, ['database']],
    ['null', ['database']],
    ['log', ['database']],
    ['reverb', ['database', 'broadcast']],
]);
