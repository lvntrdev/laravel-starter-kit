<?php

namespace Lvntr\StarterKit\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Lvntr\StarterKit\Http\Responses\ApiResponse;

class SystemHealthController extends Controller
{
    /**
     * sk:doctor komutunu çalıştır.
     *
     * JSON isteğinde (Settings tab'ı) raporu doğrudan döner — sayfa navigasyonu olmaz,
     * tab state korunur. Normal istekte Settings sayfasına redirect yapar.
     */
    public function run(): ApiResponse|RedirectResponse
    {
        Gate::authorize('system.health.view');

        $report = $this->runDoctorCommand();

        $summary = $report['summary'] ?? [];
        $failCount = $summary['fail'] ?? 0;
        $warnCount = $summary['warn'] ?? 0;

        $criticalCount = count(array_filter($report['checks'] ?? [], static fn (array $check): bool => $check['critical'] ?? false));

        [$type, $message] = match (true) {
            $criticalCount > 0 => ['error', __('sk-system-health.run_critical', ['count' => $criticalCount + $failCount])],
            $failCount > 0 => ['error', __('sk-system-health.run_fail', ['count' => $failCount])],
            $warnCount > 0 => ['warning', __('sk-system-health.run_warn', ['count' => $warnCount])],
            default => ['success', __('sk-system-health.run_ok')],
        };

        if (request()->wantsJson()) {
            return to_api(['report' => $report, 'type' => $type, 'message' => $message], $message);
        }

        session()->flash('doctor_report', $report);

        return redirect()->route('settings.index')->with($type, $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function runDoctorCommand(): array
    {
        Artisan::call('sk:doctor', ['--json' => true]);
        $raw = Artisan::output();

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return [
                'version' => 1,
                'generated_at' => now()->toISOString(),
                'summary' => ['ok' => 0, 'warn' => 0, 'fail' => 0, 'total' => 0],
                'checks' => [],
            ];
        }

        return $decoded;
    }
}
