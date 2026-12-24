<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Maintenance\Actions;

use Illuminate\Support\Facades\Artisan;
use Lvntr\StarterKit\Domain\Maintenance\MaintenanceState;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;
use RuntimeException;
use Throwable;

/**
 * Action: Take the site down. The caller must hand the secret of the returned
 * state to the browser, or the administrator is locked out as well.
 */
class EnableMaintenanceAction extends BaseAction
{
    /**
     * @throws ApiException 409 already down or busy, 503 the site could not be taken down
     */
    public function execute(): MaintenanceState
    {
        return MaintenanceState::locked(fn (): MaintenanceState => $this->enable());
    }

    private function enable(): MaintenanceState
    {
        // Outside the try: undoing here would end someone else's maintenance.
        if (app()->maintenanceMode()->active()) {
            throw ApiException::conflict((string) __('sk-maintenance.errors.already_active'));
        }

        try {
            // The output holds the secret; never log it.
            if (Artisan::call('down', ['--with-secret' => true, '--retry' => 60, '--refresh' => 60]) !== 0) {
                throw new RuntimeException('The down command failed.');
            }

            $state = MaintenanceState::current();

            if ($state->secret === null) {
                throw new RuntimeException('The maintenance driver did not keep the state.');
            }

            // The audit log has more readers than this screen: no secret, no link.
            activity('audit')->event('enabled')->log('Maintenance mode enabled');

            return $state;
        } catch (Throwable $e) {
            $this->undo();
            report($e);

            throw new ApiException(503, (string) __('sk-maintenance.errors.not_enabled'), $e);
        }
    }

    /** The command can fail after the site is already down. */
    private function undo(): void
    {
        if (rescue(fn (): int => Artisan::call('up')) !== 0) {
            rescue(fn () => app()->maintenanceMode()->deactivate());
        }
    }
}
