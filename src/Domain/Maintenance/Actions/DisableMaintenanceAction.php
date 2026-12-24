<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Maintenance\Actions;

use Illuminate\Support\Facades\Artisan;
use Lvntr\StarterKit\Domain\Maintenance\MaintenanceState;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: Open the site again. Does nothing when it is already up.
 */
class DisableMaintenanceAction extends BaseAction
{
    /**
     * @throws ApiException 409 busy, 503 the site could not be opened
     */
    public function execute(): void
    {
        MaintenanceState::locked(fn () => $this->disable());
    }

    private function disable(): void
    {
        if (! app()->maintenanceMode()->active()) {
            return;
        }

        if (Artisan::call('up') !== 0) {
            throw new ApiException(503, (string) __('sk-maintenance.errors.not_disabled'));
        }

        // The site is open now; a failing audit write must not say otherwise.
        rescue(fn () => activity('audit')->event('disabled')->log('Maintenance mode disabled'));
    }
}
