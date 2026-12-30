<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Console\Doctor\Checks\FailedJobsCheck;
use Lvntr\StarterKit\Tests\DatabaseTestCase;

uses(DatabaseTestCase::class);

beforeEach(function (): void {
    config(['queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']]);

    Schema::create('failed_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->timestamp('failed_at');
    });
});

it('is ok with the total when nothing failed in the last 24 hours', function (): void {
    DB::table('failed_jobs')->insert(['uuid' => 'a', 'failed_at' => now()->subHours(25)]);

    $report = (new FailedJobsCheck)->run();

    expect($report->isOk())->toBeTrue()->and($report->message)->toContain('1 in total');
});

it('warns about a job that failed in the last 24 hours', function (): void {
    DB::table('failed_jobs')->insert([['uuid' => 'a', 'failed_at' => now()->subHours(25)], ['uuid' => 'b', 'failed_at' => now()->subHours(23)]]);

    $report = (new FailedJobsCheck)->run();

    expect($report->isWarn())->toBeTrue()->and($report->critical)->toBeTrue()
        ->and($report->message)->toBe('1 job(s) failed in the last 24 hours (2 in total).')
        ->and($report->hint)->toContain('queue:failed');
});

it('is ok with a note when failed jobs are not in a database table', function (?string $driver): void {
    config(['queue.failed.driver' => $driver]);

    $report = (new FailedJobsCheck)->run();

    expect($report->isOk())->toBeTrue()->and($report->message)->toContain('"'.($driver ?? 'null').'"');
})->with(['file', 'dynamodb', null]);

it('warns instead of throwing when the table or the connection is missing', function (string $key, string $value): void {
    config(["queue.failed.{$key}" => $value]);

    $report = (new FailedJobsCheck)->run();

    expect($report->isWarn())->toBeTrue()->and($report->critical)->toBeTrue()->and($report->message)->toContain($value);
})->with([['table', 'no_such_table'], ['database', 'no_such_connection']]);

it('runs as `failed-jobs` in sk:doctor', function (): void {
    Artisan::call('sk:doctor', ['--json' => true, '--only' => 'failed-jobs']);

    expect(json_decode(Artisan::output(), true)['checks'])->toHaveCount(1);
});
