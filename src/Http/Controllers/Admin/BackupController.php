<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Controllers\Admin;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Lvntr\StarterKit\Domain\Backup\Actions\DeleteBackupAction;
use Lvntr\StarterKit\Domain\Backup\Actions\DownloadBackupAction;
use Lvntr\StarterKit\Domain\Backup\Actions\StartBackupAction;
use Lvntr\StarterKit\Domain\Backup\BackupRunState;
use Lvntr\StarterKit\Domain\Backup\Queries\BackupIndexQuery;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Settings > Backups. For system_admin only. The route carries the role; every
 * method checks it again.
 */
class BackupController extends Controller
{
    public function index(Request $request, BackupIndexQuery $query): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        return to_api($query->get());
    }

    public function start(Request $request, StartBackupAction $action, BackupRunState $state): ApiResponse
    {
        $user = $this->authorizeSystemAdmin($request);

        $action->execute($user->getKey());

        return to_api(['run' => $state->forPanel()], __('sk-backups.messages.started'), 202);
    }

    public function download(Request $request, string $archive, DownloadBackupAction $action): StreamedResponse
    {
        $this->authorizeSystemAdmin($request);

        return $action->execute($archive);
    }

    public function remove(Request $request, string $archive, DeleteBackupAction $action): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        $action->execute($archive);

        return to_api(message: __('sk-message.deleted', ['entity' => __('sk-backups.entity')]));
    }

    private function authorizeSystemAdmin(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->hasRole('system_admin')) {
            throw ApiException::forbidden();
        }

        return $user;
    }
}
