<?php

namespace Lvntr\StarterKit\Domain\ContentLanguage\Actions;

use App\Models\ContentLanguage;
use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: Delete a content language.
 *
 * Guard: the default content language may not be deleted — at least one
 * active default must always remain so translatable-field tabs and the
 * content fallback chain keep a language to resolve to. Promote another
 * language to default first, then delete this one.
 */
class DeleteContentLanguageAction extends BaseAction
{
    /**
     * @throws ApiException When attempting to delete the default language.
     */
    public function execute(ContentLanguage $contentLanguage): bool
    {
        $deleted = DB::transaction(function () use ($contentLanguage): bool {
            // Decided on the locked current row, not the caller's instance: a
            // concurrent promotion to default would otherwise slip past.
            $current = ContentLanguage::query()->whereKey($contentLanguage->getKey())->lockForUpdate()->first();

            if ($current === null) {
                return false;
            }

            if ($current->is_default) {
                throw ApiException::unprocessable(
                    __('sk-content-languages.errors.delete_default'),
                );
            }

            // Languages falling back to this one fall back to the default instead.
            ContentLanguage::query()->where('fallback_code', $current->code)->update(['fallback_code' => null]);

            return (bool) $current->delete();
        });

        // Audit sink (Task 8): see CreateContentLanguageAction. The model's
        // attributes are still in memory after delete(), so the subject
        // association + code/name are recorded even though the row is gone.
        if ($deleted && auth()->check()) {
            activity('audit')
                ->performedOn($contentLanguage)
                ->event('deleted')
                ->withProperties(['code' => $contentLanguage->code, 'name' => $contentLanguage->name])
                ->log('Content language deleted');
        }

        return $deleted;
    }
}
