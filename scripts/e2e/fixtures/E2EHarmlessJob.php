<?php

namespace Database\Seeders;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Does nothing and always succeeds. E2EAdminSeeder files it as a failed job for
 * failed-jobs.spec.ts; bootstrap-fixture-app.sh copies it next to the seeder.
 */
class E2EHarmlessJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}
