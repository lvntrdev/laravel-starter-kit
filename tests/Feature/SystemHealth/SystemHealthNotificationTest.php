<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Lvntr\StarterKit\Console\Doctor\DoctorReport;
use Lvntr\StarterKit\Http\Controllers\Admin\SystemHealthController;
use Lvntr\StarterKit\Tests\TestCase;

uses(TestCase::class);

it('prioritizes critical warnings and failures in health notifications', function (bool $critical, int $failures, string $type, string $key, int $count) {
    $checks = [DoctorReport::warn('Configuration', 'Optional')];
    if ($critical) {
        $checks[] = DoctorReport::criticalWarning('Scheduler', 'Missing heartbeat');
    }
    if ($failures) {
        $checks[] = DoctorReport::fail('Horizon', 'Stopped');
    }
    $report = [
        'summary' => ['warn' => count($checks) - $failures, 'fail' => $failures],
        'checks' => array_map(fn (DoctorReport $check) => $check->toArray(), $checks),
    ];

    request()->headers->set('Accept', 'application/json');
    Gate::shouldReceive('authorize')->once()->with('system.health.view');
    $artisan = Mockery::mock(Kernel::class);
    $artisan->shouldReceive('call')->once()->with('sk:doctor', ['--json' => true]);
    $artisan->shouldReceive('output')->once()->andReturn(json_encode($report));

    $kernel = Artisan::getFacadeRoot();
    Artisan::swap($artisan);
    try {
        $response = app(SystemHealthController::class)->run()->toResponse(request())->getData(true);
    } finally {
        Artisan::swap($kernel);
    }

    expect($response['data']['type'])->toBe($type)
        ->and($response['data']['message'])->toBe(__('sk-system-health.'.$key, ['count' => $count]))
        ->and($response['data']['report'])->toBe($report);
})->with([
    'advisory' => [false, 0, 'warning', 'run_warn', 1],
    'critical warning' => [true, 0, 'error', 'run_critical', 1],
    'failure' => [false, 1, 'error', 'run_fail', 1],
    'mixed' => [true, 1, 'error', 'run_critical', 2],
]);
