<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Install;

use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Console\Commands\InstallCommand;
use Symfony\Component\Process\Process;

/**
 * Preflight checks and the on-disk checkpoint behind `sk:install --resume`.
 *
 * Part of {@see InstallCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait TracksInstallProgress
{
    /**
     * Warn-only environment checks run before any file is touched. Never
     * hard-fails: a too-old / missing Node toolchain only affects the optional
     * npm step, which degrades on its own, so blocking the whole install here
     * would be worse than proceeding.
     */
    private function preflight(): void
    {
        $node = $this->detectNodeMajorVersion();

        if ($node === null) {
            $this->components->warn('Node.js was not found on PATH — the npm install/build step will be skipped. Install Node 20.19+ (Vite 7 engine floor) to build assets.');
            $this->newLine();

            return;
        }

        // Vite 7 needs Node ^20.19 || >=22.12; a bare major floor of 20 is the
        // coarse preflight gate (warn-only). The precise floor lives in the
        // NodeVersionCheck doctor check.
        if ($node < 20) {
            $this->components->warn("Node.js v{$node} detected, but the kit's frontend toolchain (Vite 7) needs Node 20.19+. The npm install/build step will be skipped — upgrade Node, then run: npm install && npm run build");
            $this->newLine();
        }
    }

    /**
     * Detect the major version of the `node` binary, or null when Node is not
     * installed / not on PATH. Pure execution wrapper around the pure parser so
     * the parsing logic stays unit-testable.
     */
    private function detectNodeMajorVersion(): ?int
    {
        try {
            $process = new Process(['node', '-v'], base_path(), null, null, 10);
            $process->run();

            if (! $process->isSuccessful()) {
                return null;
            }

            return $this->parseNodeMajorVersion($process->getOutput());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Parse `node -v` output (e.g. "v18.17.0\n") into its major version number,
     * or null when the string is not a recognizable version. Pure — unit tested.
     */
    private function parseNodeMajorVersion(string $raw): ?int
    {
        if (preg_match('/v?(\d+)\./', trim($raw), $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Whether the configured database connection currently accepts a PDO
     * handle. Used to skip (rather than crash on) the migration/seeder/permission
     * steps when the DB is unreachable.
     */
    private function databaseReachable(): bool
    {
        try {
            DB::connection()->getPdo();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Absolute path to the resume checkpoint file.
     */
    private function progressFilePath(): string
    {
        return storage_path('starter-kit/install-progress.json');
    }

    /**
     * Load the completed-step list + metadata from a prior interrupted run.
     * Absent / malformed file leaves the in-memory state empty (clean start).
     */
    private function loadProgress(): void
    {
        $path = $this->progressFilePath();

        if (! $this->files->exists($path)) {
            return;
        }

        $data = json_decode($this->files->get($path), true);

        if (! is_array($data)) {
            return;
        }

        $this->completedSteps = array_values(array_filter(
            $data['completed'] ?? [],
            'is_string',
        ));
        $this->progressMeta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
    }

    /**
     * Record a step as completed and flush the checkpoint to disk so an
     * interruption on the NEXT step still leaves this one marked done.
     */
    private function markStepComplete(string $label): void
    {
        if (! in_array($label, $this->completedSteps, true)) {
            $this->completedSteps[] = $label;
        }

        $this->persistProgress();
    }

    /**
     * Write the current checkpoint (completed steps + metadata) to disk,
     * creating the storage/starter-kit directory on demand.
     *
     * Atomic for the same reason the registry is: this file is written between
     * steps precisely so an interruption is survivable, and the interruption
     * most likely to truncate it is one that lands DURING the write. A
     * half-written checkpoint parses as `null`, loadProgress() reads it as a
     * clean start, and the resume then redoes steps that already ran.
     */
    private function persistProgress(): void
    {
        if ($this->dryRun) {
            return;
        }

        $this->atomicPut($this->progressFilePath(), json_encode([
            'completed' => $this->completedSteps,
            'meta' => $this->progressMeta,
            'updated_at' => date('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Remove the checkpoint after a fully successful install so the next run is
     * a clean re-install rather than a resume.
     */
    private function clearProgress(): void
    {
        if ($this->dryRun) {
            return;
        }

        $path = $this->progressFilePath();

        if ($this->files->exists($path)) {
            $this->files->delete($path);
        }
    }

    /**
     * Pure decision: has this step already finished in a prior run we are now
     * resuming? Kept side-effect free so it is unit testable in isolation.
     *
     * @param  list<string>  $completed
     */
    private function stepAlreadyCompleted(string $label, bool $resuming, array $completed): bool
    {
        return $resuming && in_array($label, $completed, true);
    }

    /**
     * Pure decision: is this a first install? A resumed/re-run install (progress
     * checkpoint present) inherits the ORIGINAL decision from the checkpoint so
     * it keeps ejecting the default domains it started with.
     *
     * On a clean run the absence of the hash registry is no longer enough on its
     * own: the registry is git-ignored and routinely lost, so it is now the
     * absence of the registry AND the absence of any evidence that the kit has
     * already been installed here. That pairing is what keeps a --force run over
     * a detected installation out of the first-install-only branches — the eject,
     * the FIRST_INSTALL_ONLY env seeding and the dedicated-key generation all
     * hang off this flag, and every one of them is wrong on an app that already
     * has data.
     *
     * @param  array<string, mixed>  $meta
     */
    private function computeFirstInstall(
        bool $progressExisted,
        array $meta,
        bool $noHashRegistry,
        bool $existingAppDetected = false,
    ): bool {
        if ($progressExisted) {
            return (bool) ($meta['first_install'] ?? false);
        }

        return $noHashRegistry && ! $existingAppDetected;
    }
}
