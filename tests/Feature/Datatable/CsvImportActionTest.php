<?php

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Lvntr\StarterKit\Domain\DatatableImport\BaseCsvImportAction;

/*
|--------------------------------------------------------------------------
| CSV import — reading, mapping, validation, all-or-nothing write
|--------------------------------------------------------------------------
*/

class CsvImportTestAction extends BaseCsvImportAction
{
    public int $rulesCalls = 0;

    public function columns(Authenticatable $user): array
    {
        return [
            ['key' => 'full_name', 'label' => 'İsim Soyisim', 'required' => true],
            ['key' => 'email', 'label' => 'E-posta', 'required' => true, 'distinct' => true],
            ['key' => 'city', 'label' => 'Şehir / İl'],
            ['key' => 'status', 'label' => 'Durum', 'options' => [
                'active' => 'Aktif',
                'passive' => 'PASİF',
                'one' => 'Same',
                'two' => 'Same',
                'three' => 'Passive',
            ]],
        ];
    }

    public function rules(Authenticatable $user): array
    {
        $this->rulesCalls++;

        return [
            'full_name' => 'required|string|max:50',
            'email' => 'required|email',
            'city' => 'nullable|string',
            'status' => 'nullable|in:active,passive,one,two,three',
        ];
    }

    public function importRow(array $row, Authenticatable $user): void
    {
        if ($row['full_name'] === 'BOOM') {
            throw new RuntimeException('row failed');
        }

        DB::table('csv_import_items')->insert($row);
    }
}

beforeEach(function (): void {
    Schema::dropIfExists('csv_import_items');
    Schema::create('csv_import_items', function (Blueprint $table): void {
        $table->id();
        $table->string('full_name');
        $table->string('email')->unique();
        $table->string('city')->nullable();
        $table->string('status')->nullable();
    });

    $this->files = [];
});

afterEach(function (): void {
    Schema::dropIfExists('csv_import_items');
    array_map('unlink', $this->files);
});

function csvImportFile(string $content): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'csv-import-');
    file_put_contents($path, $content);
    test()->files = [...test()->files, $path];

    return $path;
}

/** @param  array<string, mixed>|null  $mapping */
function csvImportPreview(string $content, ?array $mapping = null): array
{
    // Through JSON: that is what the dialog receives.
    $preview = (new CsvImportTestAction)->preview(csvImportFile($content), $mapping, new AuthUser);

    return json_decode((string) json_encode($preview), true);
}

/** @param  array<string, mixed>  $mapping */
function csvImportRun(string $content, array $mapping = ['full_name' => 0, 'email' => 1]): int
{
    return (new CsvImportTestAction)->execute(csvImportFile($content), $mapping, new AuthUser);
}

/** @return array<string, list<string>> */
function csvImportErrors(Closure $callback): array
{
    try {
        $callback();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    throw new RuntimeException('No ValidationException was thrown.');
}

// ── Reading ───────────────────────────────────────────────────────────────────

it('reads a UTF-8 file with BOM and every supported delimiter', function (string $delimiter): void {
    $preview = csvImportPreview("\xEF\xBB\xBFfull_name{$delimiter}email\n\"Şule, A; B\"{$delimiter}s@example.test\n");

    expect($preview['headers'])->toBe(['full_name', 'email'])
        ->and($preview['sample'])->toBe([['full_name' => 'Şule, A; B', 'email' => 's@example.test']])
        ->and($preview['error_count'])->toBe(0);
})->with([',', ';', "\t"]);

it('finds the delimiter outside quoted headers', function (string $header, array $expected): void {
    expect(csvImportPreview($header."\nA;42\n")['headers'])->toBe($expected);
})->with([
    'as many commas in quotes' => ['SKU;"Price, USD"', ['SKU', 'Price, USD']],
    'more commas in quotes' => ['SKU;"Price, in ""USD"", net"', ['SKU', 'Price, in "USD", net']],
    'line break in quotes' => ["\"SKU,\n,\";Price", ["SKU,\n,", 'Price']],
    'space before the quote' => [' "Name, full";Email', ['Name, full', 'Email']],
    'quoted fields only' => ['"a,b,c";"d,e"', ['a,b,c', 'd,e']],
    'very long header' => [str_repeat('x', 400_000).';Name', [str_repeat('x', 400_000), 'Name']],
    'stray quote' => ['5" pipe;Price', ['5" pipe', 'Price']],
]);

it('converts a Windows-1254 file', function (): void {
    $content = mb_convert_encoding("İsim Soyisim;E-posta\r\nIşık Ğü;i@example.test\r\n", 'Windows-1254', 'UTF-8');

    $preview = csvImportPreview($content);

    expect($preview['headers'])->toBe(['İsim Soyisim', 'E-posta'])
        ->and($preview['sample'][0]['full_name'])->toBe('Işık Ğü');
});

it('keeps spreadsheet row numbers across line breaks in cells and blank rows', function (): void {
    $preview = csvImportPreview("full_name,email\n\"Two\nlines\",a@example.test\n\n,,\nAda,not-an-email\n");

    expect($preview['rows'])->toBe(2)
        ->and($preview['sample'][0]['full_name'])->toBe("Two\nlines")
        ->and(array_keys($preview['errors']))->toBe(['rows.5.email']);
});

it('refuses an empty, missing or binary file', function (?string $content): void {
    $path = $content === null ? '/nonexistent/file.csv' : csvImportFile($content);

    expect(csvImportErrors(fn () => (new CsvImportTestAction)->preview($path, null, new AuthUser)))
        ->toBe(['file' => [__('sk-datatable.import_unreadable_file')]]);
})->with(['', "\xEF\xBB\xBF", " \n", "full_name,email\nA\0B,c", null]);

it('refuses a file above the row cap and accepts one at the cap', function (): void {
    config(['starter-kit.datatable.import_max_rows' => 2]);
    $two = "full_name,email\nA,a@example.test\n\nB,b@example.test\n";

    expect(csvImportPreview($two)['rows'])->toBe(2)
        ->and(csvImportErrors(fn () => csvImportPreview($two."C,c@example.test\n")))
        ->toBe(['file' => [__('sk-datatable.import_too_many_rows', ['max' => 2])]]);
});

// ── Mapping ───────────────────────────────────────────────────────────────────

it('matches headers by label or key, ignoring case, accents and punctuation', function (): void {
    $preview = csvImportPreview("SEHIR IL;Not;EMAIL;isim soyısım\nIzmir;x;a@example.test;Ada\n");

    expect($preview['mapping'])->toBe(['full_name' => 3, 'email' => 2, 'city' => 0])
        ->and($preview['missing'])->toBe([])
        ->and($preview['sample'][0])->toBe(['full_name' => 'Ada', 'email' => 'a@example.test', 'city' => 'Izmir']);
});

it('does not match unrelated headers in another script', function (): void {
    expect(csvImportPreview("名前,Почта,---\na,b,c\n")['mapping'])->toBe([]);
});

it('accepts a mapping of digit strings and treats null and empty as not mapped', function (): void {
    $preview = csvImportPreview("a,b\nAda,a@example.test\n", ['full_name' => '0', 'email' => '1', 'city' => '', 'status' => null]);

    expect($preview['mapping'])->toBe(['full_name' => 0, 'email' => 1])
        ->and($preview['error_count'])->toBe(0);
});

it('refuses an invalid mapping', function (array $mapping): void {
    $content = "a,b\nAda,a@example.test\n";

    foreach ([fn () => csvImportPreview($content, $mapping), fn () => csvImportRun($content, $mapping)] as $call) {
        expect(csvImportErrors($call))->toBe(['mapping' => [__('sk-datatable.import_invalid_mapping')]]);
    }
})->with([
    'unknown key' => [['full_name' => 0, 'email' => 1, 'password' => null]],
    'out of range' => [['full_name' => 0, 'email' => 2]],
    'negative' => [['full_name' => 0, 'email' => '-1']],
    'not an integer' => [['full_name' => 0, 'email' => '1.0']],
    'array' => [['full_name' => 0, 'email' => [1]]],
    'index used twice' => [['full_name' => 0, 'email' => '0']],
]);

it('reports unmapped required columns without validating rows', function (): void {
    $content = "full_name\n\n\"\"\nAda\n";
    $preview = (new CsvImportTestAction)->preview(csvImportFile($content), [], new AuthUser);

    expect($preview['missing'])->toBe(['İsim Soyisim', 'E-posta'])
        ->and($preview['error_count'])->toBe(0)
        ->and(json_encode($preview))->toContain('"mapping":{}', '"sample":[{}]', '"errors":{}');

    expect(csvImportErrors(fn () => csvImportRun($content, ['full_name' => 0])))->toHaveKey('mapping');
});

// ── Cells and validation ──────────────────────────────────────────────────────

it('normalises cells: trim, empty to null, formula guard, option labels', function (): void {
    $preview = csvImportPreview(implode("\n", [
        'full_name,email,city,status',
        " '=Ada ,a@example.test,\u{00A0},AKTİF",
        "'Bob,b@example.test,'-5,pasif",
        'Cem,c@example.test,x,active',
        'Dua,d@example.test',
    ]));

    expect($preview['sample'])->toBe([
        ['full_name' => '=Ada', 'email' => 'a@example.test', 'city' => null, 'status' => 'active'],
        ['full_name' => "'Bob", 'email' => 'b@example.test', 'city' => '-5', 'status' => 'passive'],
        ['full_name' => 'Cem', 'email' => 'c@example.test', 'city' => 'x', 'status' => 'active'],
        ['full_name' => 'Dua', 'email' => 'd@example.test', 'city' => null, 'status' => null],
    ])->and($preview['error_count'])->toBe(0);
});

it('reads an exact option value as itself, not as the label of another option', function (): void {
    csvImportRun("Ad,Mail,Durum\nA,a@example.com,passive\nB,b@example.com,Passive\n", ['full_name' => 0, 'email' => 1, 'status' => 2]);

    expect(DB::table('csv_import_items')->pluck('status')->all())->toBe(['passive', 'three']);
});

it('does not pick one of two options with the same label', function (): void {
    $preview = csvImportPreview("full_name,email,status\nAda,a@example.test,Same\n");

    expect($preview['sample'][0]['status'])->toBe('Same')
        ->and(array_keys($preview['errors']))->toBe(['rows.2.status']);
});

it('refuses a row with more values than headers, but not empty extra cells', function (): void {
    $content = "a,b\nAda,a@example.test,,\nByron, Bob,b@example.test\n";
    $errors = ['rows.3' => [__('sk-datatable.import_too_many_cells')]];

    expect(csvImportPreview($content, ['full_name' => 0, 'email' => 1])['errors'])->toBe($errors)
        ->and(csvImportErrors(fn () => csvImportRun($content)))->toBe($errors)
        ->and(DB::table('csv_import_items')->count())->toBe(0);
});

it('reports a value repeated inside the file, ignoring case', function (): void {
    $preview = csvImportPreview("full_name,email\nA,a@example.test\nB,b@example.test\nC,A@Example.test\n");

    expect($preview['errors'])->toBe([
        'rows.4.email' => [__('sk-datatable.import_duplicate_in_file', ['row' => 2])],
    ]);
});

it('uses the translated label in messages, resolves the rules once and caps the preview errors', function (): void {
    $action = new CsvImportTestAction;
    $preview = $action->preview(csvImportFile("full_name,email\n".str_repeat("Ada,\n", 120)), null, new AuthUser);

    expect($preview['error_count'])->toBe(120)
        ->and($preview['errors'])->toHaveCount(100)
        ->and($preview['errors']['rows.2.email'][0])->toContain('E-posta')
        ->and($preview['sample'])->toHaveCount(5)
        ->and($action->rulesCalls)->toBe(1);
});

// ── Writing ───────────────────────────────────────────────────────────────────

it('writes every row and returns the count', function (): void {
    expect(csvImportRun("a,b\nAda,a@example.test\nBob,b@example.test\n", ['full_name' => '0', 'email' => '1']))->toBe(2)
        ->and(DB::table('csv_import_items')->pluck('email')->all())->toBe(['a@example.test', 'b@example.test']);
});

it('writes nothing when one row is invalid', function (): void {
    $errors = csvImportErrors(fn () => csvImportRun("a,b\nAda,a@example.test\nBob,nope\n"));

    expect(array_keys($errors))->toBe(['rows.3.email'])
        ->and(DB::table('csv_import_items')->count())->toBe(0);
});

it('rolls back earlier rows when a later one throws', function (): void {
    expect(fn () => csvImportRun("a,b\nAda,a@example.test\nBOOM,b@example.test\n"))
        ->toThrow(RuntimeException::class, 'row failed');

    expect(DB::table('csv_import_items')->count())->toBe(0);
});

it('turns a unique violation into a row error and rolls back', function (): void {
    DB::table('csv_import_items')->insert(['full_name' => 'Old', 'email' => 'b@example.test']);

    expect(csvImportErrors(fn () => csvImportRun("a,b\nAda,a@example.test\nBob,b@example.test\n")))
        ->toBe(['rows.3' => [__('sk-datatable.import_already_exists')]])
        ->and(DB::table('csv_import_items')->pluck('full_name')->all())->toBe(['Old']);
});
