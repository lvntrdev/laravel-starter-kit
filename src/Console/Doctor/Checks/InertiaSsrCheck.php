<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Doctor\Checks;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Vite;
use Inertia\Ssr\BundleDetector;
use Lvntr\StarterKit\Console\Doctor\DoctorCheck;
use Lvntr\StarterKit\Console\Doctor\DoctorReport;
use Throwable;

final class InertiaSsrCheck implements DoctorCheck
{
    public function name(): string
    {
        return (string) __('sk-doctor.ssr.name');
    }

    public function run(): DoctorReport
    {
        if (config('inertia.ssr.invalid_port')) {
            return $this->failure('invalid');
        }

        if (! config('inertia.ssr.enabled')) {
            return DoctorReport::ok($this->name(), __('sk-doctor.ssr.disabled'));
        }

        if (Vite::isRunningHot()) {
            return DoctorReport::ok($this->name(), __('sk-doctor.ssr.hot'));
        }

        $url = rtrim((string) config('inertia.ssr.url'), '/');
        $parts = parse_url($url);
        if (! isset($parts['host']) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['query']) || isset($parts['fragment']) || ($parts['port'] ?? 1) < 1) {
            return $this->failure('invalid');
        }

        $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
        $local = in_array($parts['host'], ['127.0.0.1', 'localhost', '[::1]'], true);
        if ($local) {
            $bundle = app(BundleDetector::class)->detect();
            if (! $bundle && config('inertia.ssr.ensure_bundle_exists', true)) {
                return $this->failure('missing', $port);
            }

            $marker = dirname($bundle ?: base_path('bootstrap/ssr/app.js')).'/sk-ssr-port.txt';
            if (is_file($marker) && trim((string) @file_get_contents($marker)) !== (string) $port) {
                return $this->failure('mismatch', $port);
            }
        }

        // Never invoke render/shutdown, follow redirects or expose a URL containing credentials.
        try {
            $response = Http::withoutRedirecting()->connectTimeout(1)->timeout(2)->get($url.'/health');
            if (! $response->ok() || $response->json('status') !== 'OK' || ! is_numeric($response->json('timestamp'))) {
                return $this->failure('unexpected', $port);
            }
        } catch (Throwable) {
            return $this->failure('offline', $port);
        }

        if ($local && $port === 13714) {
            return DoctorReport::warn($this->name(), __('sk-doctor.ssr.shared'), __('sk-doctor.ssr.hint'));
        }

        return DoctorReport::ok($this->name(), __('sk-doctor.ssr.ready', ['port' => $port]));
    }

    private function failure(string $reason, ?int $port = null): DoctorReport
    {
        return DoctorReport::fail($this->name(), __('sk-doctor.ssr.'.$reason, ['port' => $port]), __('sk-doctor.ssr.hint'));
    }
}
