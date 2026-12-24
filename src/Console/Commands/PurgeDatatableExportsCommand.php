<?php

namespace Lvntr\StarterKit\Console\Commands;

use Illuminate\Console\Command;
use Lvntr\StarterKit\Domain\DatatableExport\DatatableExportStore;

class PurgeDatatableExportsCommand extends Command
{
    protected $signature = 'datatable:purge-exports';

    protected $description = 'Delete queued datatable export files older than the configured retention.';

    public function handle(DatatableExportStore $store): int
    {
        $this->info("Purged {$store->purgeExpired()} expired export file(s).");

        return Command::SUCCESS;
    }
}
