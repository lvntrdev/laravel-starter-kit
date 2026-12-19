<?php

/*
|--------------------------------------------------------------------------
| Personal data is masked before it is written
|--------------------------------------------------------------------------
|
| Asserted on what was stored (log file bytes, raw activity_log columns), not
| on the masker's return value: the wiring is the part that can silently break.
| All values are synthetic.
|
*/

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Support\PersonalDataMasker;
use Spatie\Activitylog\Support\ActivityBuffer;

beforeEach(function (): void {
    config([
        'starter-kit.log_masking.enabled' => true,
        'logging.default' => 'stack',
        'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['masking']],
        'logging.channels.masking' => ['driver' => 'single', 'path' => storage_path('logs/sk-masking.log'), 'replace_placeholders' => true],
    ]);

    Schema::create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableMorphs('subject');
        $table->string('event')->nullable();
        $table->nullableMorphs('causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });
});

afterEach(function (): void {
    Schema::dropIfExists('activity_log');
    @unlink(storage_path('logs/sk-masking.log'));
});

function maskedLog(): string
{
    return (string) file_get_contents(storage_path('logs/sk-masking.log'));
}

it('masks by key, keeps the rest and stays stable when applied twice', function (): void {
    $once = PersonalDataMasker::maskArray([
        'email' => 'jane@example.com',
        'firstName' => 'Ayşe',
        'customer_phone' => '+90 532 123 45 67',
        'phone' => 5321234567,
        'billingAddress' => ['city' => 'İstanbul', 'lines' => ['Örnek Sokak 5']],
        'TCKN' => '10000000146',
        'birth_date' => new DateTimeImmutable('1990-01-01'),
        'apiToken' => 'synthetic',
        'surname' => null,
        'password' => true,
        'order_id' => 4711,
        'name' => 'Editor',
        'ip_address' => '10.0.0.1',
        'phone_verified_at' => '2026-01-01',
        'note' => 'ask jane@example.com today',
    ]);

    expect($once)->toBe([
        'email' => 'j***@example.com',
        'firstName' => 'A***',
        'customer_phone' => '***67',
        'phone' => '***67',
        'billingAddress' => ['city' => 'İs***', 'lines' => ['Ör***']],
        'TCKN' => '***',
        'birth_date' => '***',
        'apiToken' => '***',
        'surname' => null,
        'password' => true,
        'order_id' => 4711,
        'name' => 'Editor',
        'ip_address' => '10.0.0.1',
        'phone_verified_at' => '2026-01-01',
        'note' => 'ask j***@example.com today',
    ])->and(PersonalDataMasker::maskArray($once))->toBe($once);
});

it('never leaves a valid email or an excepted credential readable', function (): void {
    config(['starter-kit.log_masking.except' => ['token', 'phone']]);

    expect(PersonalDataMasker::maskArray([
        'email' => 'alice!@example.com',
        'contact_email' => '"john.doe"@example.com',
        'note' => 'ask alice!@example.com',
        'access_token' => 'synthetic',
        'phone' => '5551234567',
    ]))->toBe([
        'email' => 'a***@example.com',
        'contact_email' => '"***@example.com',
        'note' => 'ask a***@example.com',
        'access_token' => '***',
        'phone' => '5551234567',
    ]);
});

it('masks every log channel without any logging config', function (): void {
    Context::add('email', 'context@example.com');

    Log::info('Mail to {email}, copy to other@example.com', [
        'email' => 'jane@example.com',
        'address' => 'Example Street 5',
        'dto' => new class
        {
            public string $last_name = 'Yilmazoglu';
        },
        'order_id' => 4711,
    ]);

    expect(maskedLog())
        ->toContain('Mail to j***@example.com, copy to o***@example.com')
        ->toContain('"address":"Ex***"', '"last_name":"Yi***"', '"order_id":4711', 'c***@example.com')
        ->not->toContain('jane@', 'other@', 'context@', 'Example Street', 'Yilmazoglu');
});

it('keeps the exception object for error trackers', function (): void {
    $exception = new RuntimeException('boom');

    expect(PersonalDataMasker::maskArray(['exception' => $exception])['exception'])->toBe($exception);
});

it('keeps query values out of the log when a query fails', function (): void {
    (new StarterKitServiceProvider(app()))->register();
    DB::purge();

    try {
        DB::table('missing_table')->insert(['last_name' => 'Yilmazoglu']);
    } catch (Throwable $e) {
        Log::error($e->getMessage(), ['exception' => $e]);
    }

    expect(maskedLog())->toContain('missing_table')->not->toContain('Yilmazoglu');
});

it('masks activity rows, buffered ones included', function (bool $buffered): void {
    config(['activitylog.buffer.enabled' => $buffered]);
    // ActivitylogServiceProvider is not booted here; it shares the buffer the same way.
    app()->scoped(ActivityBuffer::class);

    activity('audit')
        ->withProperties(['email' => 'jane@example.com', 'iban' => 'SYNTHETIC-IBAN', 'user_id' => 7])
        ->withChanges(['attributes' => ['first_name' => 'Mehmet'], 'old' => ['first_name' => 'Mustafa']])
        ->log('Invited jane@example.com');

    app(ActivityBuffer::class)->flush();

    $row = DB::table('activity_log')->sole();

    expect($row->description)->toBe('Invited j***@example.com')
        ->and(json_decode($row->properties, true))->toBe(['email' => 'j***@example.com', 'iban' => '***', 'user_id' => 7])
        ->and(json_decode($row->attribute_changes, true))->toBe(['attributes' => ['first_name' => 'Me***'], 'old' => ['first_name' => 'Mu***']]);
})->with([false, true]);

it('writes everything unchanged while the switch is off', function (): void {
    config(['starter-kit.log_masking.enabled' => false]);

    Log::info('Mail', ['email' => 'jane@example.com']);
    activity()->withProperties(['email' => 'jane@example.com'])->log('Mail');

    expect(maskedLog())->toContain('jane@example.com')
        ->and(DB::table('activity_log')->value('properties'))->toContain('jane@example.com')
        ->and(PersonalDataMasker::ENABLED_DEFAULT)->toBeFalse();
});

it('reaches new projects only', function (): void {
    $root = dirname(__DIR__, 3);

    expect(file_get_contents($root.'/stubs/.env.example'))->toContain("\nSTARTER_KIT_LOG_MASKING=true")
        ->and(file_get_contents($root.'/src/Console/Commands/InstallCommand.php'))->toContain("'STARTER_KIT_LOG_MASKING',");
});
