<?php

namespace App\Policies;

use App\Models\FileFolder;
use App\Models\User;
use Lvntr\StarterKit\Domain\FileManager\Support\ContextRegistry;

/**
 * Authorization rules for FileFolder records.
 *
 * Additive layer on top of the route-level `check.permission` middleware
 * and the FileManager `ContextRegistry` policy hooks. Use this when a
 * controller needs explicit row-level gating for folder operations
 * (`$this->authorize('update', $folder)`).
 *
 * ContextRegistry-driven flows continue to delegate to their context's
 * authorizer closure — this policy only fires when Laravel's Gate is
 * called directly on a FileFolder instance.
 */
class FileFolderPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('files.read');
    }

    public function view(User $actor, FileFolder $folder): bool
    {
        return $this->allows($actor, 'read', $folder);
    }

    public function create(User $actor): bool
    {
        return $actor->can('files.create');
    }

    public function update(User $actor, FileFolder $folder): bool
    {
        return $this->allows($actor, 'update', $folder);
    }

    public function delete(User $actor, FileFolder $folder): bool
    {
        return $this->allows($actor, 'delete', $folder);
    }

    /**
     * Ask the folder's own FileManager context. `files.*` speaks about the
     * global bucket only; alone it would open every user's private folders.
     */
    private function allows(User $actor, string $ability, FileFolder $folder): bool
    {
        $contexts = app(ContextRegistry::class);
        $key = $contexts->keyForModel((string) $folder->owner_type);
        $owner = $folder->owner;

        return $key !== null && $owner !== null && $contexts->get($key)->authorize($actor, $ability, $owner);
    }
}
