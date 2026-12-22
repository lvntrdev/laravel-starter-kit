<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Doctor\Checks;

use Lvntr\StarterKit\Console\Doctor\DoctorCheck;
use Lvntr\StarterKit\Console\Doctor\DoctorReport;

/**
 * Finds a definition seeder from before Settings > Definitions existed.
 *
 * That version soft-deletes every key that is not in its own array, so the next
 * `db:seed` would remove the entries customers added in the panel. The seeder is
 * the app's file and sk:update leaves an edited copy alone, which is the normal
 * case here: adding definitions means editing it.
 */
class DefinitionSeederCheck implements DoctorCheck
{
    public function name(): string
    {
        return (string) __('sk-doctor.definition_seeder.name');
    }

    public function run(): DoctorReport
    {
        foreach (glob(database_path('seeders/*.php')) ?: [] as $file) {
            $source = (string) file_get_contents($file);

            if (str_contains($source, 'cleanRemovedRows') && str_contains($source, 'Definition::') && ! str_contains($source, 'is_system')) {
                return DoctorReport::warn(
                    $this->name(),
                    (string) __('sk-doctor.definition_seeder.outdated', ['file' => basename($file)]),
                    (string) __('sk-doctor.definition_seeder.outdated_hint')
                );
            }
        }

        return DoctorReport::ok($this->name(), (string) __('sk-doctor.definition_seeder.ok'));
    }
}
