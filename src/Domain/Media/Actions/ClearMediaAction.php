<?php

namespace Lvntr\StarterKit\Domain\Media\Actions;

use Illuminate\Database\Eloquent\Model;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Spatie\MediaLibrary\HasMedia;

/**
 * Action: Clear all files from a media collection.
 */
class ClearMediaAction extends BaseAction
{
    /** @param Model&HasMedia $model */
    public function execute(Model $model, string $collection): void
    {
        $model->clearMediaCollection($collection);
    }
}
