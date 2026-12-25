<?php

/*
|--------------------------------------------------------------------------
| MakeDomainCommand — --from-table
|--------------------------------------------------------------------------
|
| Fields, ID type and soft deletes are read from an existing table via
| Schema::getColumns(); no migration is generated and the id-type /
| soft-delete prompts are skipped (no --id-type / --no-soft-deletes is
| passed, so an unexpected prompt would fail the test).
|
| Tables are created inline on the in-memory SQLite connection. Testbench's
| app_path persists across runs, so generated artifacts are removed first.
|
*/

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @return array<string, mixed>
 */
function fromTableArgs(string $name, string $table): array
{
    return [
        'name' => $name,
        '--from-table' => $table,
        '--no-admin' => true,
        '--no-api' => true,
        '--no-events' => true,
        '--vue' => 'none',
    ];
}

function cleanFromTableArtifacts(string $model, string ...$tables): void
{
    @unlink(app_path("Models/{$model}.php"));

    foreach ($tables as $table) {
        foreach (glob(database_path("migrations/*_create_{$table}_table.php")) ?: [] as $file) {
            @unlink($file);
        }
    }
}

it('reads fields and types from an existing table, skips timestamps and generates no migration', function () {
    cleanFromTableArtifacts('LegacyInvoice', 'billing_invoices', 'legacy_invoices');

    // Raw DDL keeps the declared type names, so MySQL/PostgreSQL spellings are exercised too.
    DB::statement('CREATE TABLE billing_invoices (
        id integer primary key autoincrement,
        number varchar(255) not null,
        notes text,
        body longtext,
        is_paid tinyint(1),
        active boolean,
        flag bool,
        qty int4,
        big int8,
        total numeric(10, 2),
        rate double,
        meta json,
        meta_b jsonb,
        issued_on date,
        paid_at datetime,
        sent_at timestamptz,
        shape geometry,
        created_at datetime,
        updated_at datetime,
        deleted_at datetime
    )');

    $this->artisan('make:sk-domain', fromTableArgs('LegacyInvoice', 'billing_invoices'))
        ->expectsOutputToContain('number:string, notes:text, body:longText, is_paid:boolean, active:boolean, flag:boolean, qty:integer, big:bigInteger, total:decimal, rate:float, meta:json, meta_b:json, issued_on:date, paid_at:dateTime, sent_at:timestamp, shape:string')
        ->expectsConfirmation('Proceed with this configuration?', 'yes')
        ->assertSuccessful();

    $model = file_get_contents(app_path('Models/LegacyInvoice.php'));

    expect($model)
        ->toContain("protected \$table = 'billing_invoices';")
        ->toContain('use SoftDeletes;')
        ->not->toContain('HasUuids')
        ->toContain("'number',")
        ->not->toContain("'id',")
        ->not->toContain("'created_at',")
        ->not->toContain("'updated_at',")
        ->not->toContain("'deleted_at',");

    expect(glob(database_path('migrations/*_create_billing_invoices_table.php')))->toBe([])
        ->and(glob(database_path('migrations/*_create_legacy_invoices_table.php')))->toBe([]);
});

it('detects a string primary key as uuid and no soft deletes', function () {
    cleanFromTableArtifacts('TableTicket', 'table_tickets');

    DB::statement('CREATE TABLE table_tickets (id char(36) primary key, subject varchar(255), created_at datetime, updated_at datetime)');

    $this->artisan('make:sk-domain', fromTableArgs('TableTicket', 'table_tickets'))
        ->expectsOutputToContain('subject:string')
        ->expectsConfirmation('Proceed with this configuration?', 'yes')
        ->assertSuccessful();

    $model = file_get_contents(app_path('Models/TableTicket.php'));

    expect($model)
        ->toContain('use HasUuids;')
        ->not->toContain('SoftDeletes')
        ->not->toContain('protected $table');

    expect(glob(database_path('migrations/*_create_table_tickets_table.php')))->toBe([]);
});

it('maps Blueprint-built SQLite columns', function () {
    cleanFromTableArtifacts('TableCoupon', 'table_coupons');

    Schema::create('table_coupons', function ($table) {
        $table->id();
        $table->string('code');
        $table->boolean('enabled');
        $table->decimal('amount', 8, 2);
        $table->timestamps();
    });

    $this->artisan('make:sk-domain', fromTableArgs('TableCoupon', 'table_coupons'))
        ->expectsOutputToContain('code:string, enabled:boolean, amount:decimal')
        ->expectsConfirmation('Proceed with this configuration?', 'yes')
        ->assertSuccessful();

    expect(file_get_contents(app_path('Models/TableCoupon.php')))
        ->not->toContain('HasUuids')
        ->not->toContain('SoftDeletes');
});

it('fails with a clear message when the table does not exist', function () {
    $this->artisan('make:sk-domain', fromTableArgs('Ghost', 'no_such_table'))
        ->expectsOutputToContain('Table not found: no_such_table')
        ->assertFailed();
});

it('rejects a table without timestamps before writing anything', function () {
    cleanFromTableArtifacts('TableTag', 'table_tags');

    DB::statement('CREATE TABLE table_tags (id integer primary key, label varchar(255))');

    $this->artisan('make:sk-domain', fromTableArgs('TableTag', 'table_tags'))
        ->expectsOutputToContain('missing required column(s): created_at, updated_at')
        ->assertFailed();

    expect(file_exists(app_path('Models/TableTag.php')))->toBeFalse();
});

it('rejects --from-table combined with --fields or --from-migration', function (string $option, string $value) {
    $this->artisan('make:sk-domain', array_merge(fromTableArgs('Clash', 'clashes'), [$option => $value]))
        ->expectsOutputToContain('--from-table cannot be combined with --from-migration or --fields.')
        ->assertFailed();
})->with([
    'fields' => ['--fields', 'name:string'],
    'from-migration' => ['--from-migration', 'create_clashes_table.php'],
]);

it('hides secret-looking columns of an existing table and leaves them out of the module', function () {
    cleanFromTableArtifacts('LegacyAccount', 'legacy_accounts');
    DB::statement('CREATE TABLE legacy_accounts (
        id integer primary key autoincrement,
        label varchar(255) not null,
        api_token varchar(255),
        two_factor_secret text,
        remember_token varchar(100),
        token_count integer,
        created_at datetime,
        updated_at datetime
    )');

    try {
        $this->artisan('make:sk-domain', fromTableArgs('LegacyAccount', 'legacy_accounts'))
            ->expectsConfirmation('Proceed with this configuration?', 'yes')
            ->expectsOutputToContain('api_token, two_factor_secret, remember_token')
            ->assertSuccessful();

        $model = (string) file_get_contents(app_path('Models/LegacyAccount.php'));
        preg_match('/\$fillable = \[(.*?)\]/s', $model, $fillable);
        preg_match('/\$hidden = \[(.*?)\]/s', $model, $hidden);

        expect($fillable[1])->toContain('label')->toContain('token_count')
            ->not->toContain('api_token')->not->toContain('secret')->not->toContain('remember_token')
            ->and($hidden[1])->toContain("'api_token'")->toContain("'two_factor_secret'")->toContain("'remember_token'");
    } finally {
        cleanFromTableArtifacts('LegacyAccount', 'legacy_accounts');
        DB::statement('DROP TABLE legacy_accounts');
    }
});
