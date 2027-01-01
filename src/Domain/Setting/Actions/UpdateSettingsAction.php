<?php

namespace Lvntr\StarterKit\Domain\Setting\Actions;

use App\Models\Setting;
use InvalidArgumentException;
use Lvntr\StarterKit\Domain\Setting\DTOs\SettingsPayload;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;

/**
 * Action: Update a settings group.
 * Generic action that persists any settings DTO to the given group.
 */
class UpdateSettingsAction extends BaseAction
{
    /**
     * Persist a settings DTO that exposes its keys through toArray().
     */
    public function execute(string $group, BaseDTO $dto): void
    {
        if ($dto instanceof SettingsPayload) {
            Setting::setGroup($group, $dto->toArray());

            return;
        }

        // Existing consumers can pass their own BaseDTO with a toArray method.
        $serialize = [$dto, 'toArray'];

        if (! is_callable($serialize)) {
            throw new InvalidArgumentException('A settings DTO must expose a public toArray() method.');
        }

        Setting::setGroup($group, $serialize());
    }
}
