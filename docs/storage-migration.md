# Storage Migration

Moves the Media Library files of an installed app from one storage provider to another, without losing a single file. Use it when you change `media_disk` and want the **existing** files to follow, or before closing an account at the old provider.

Changing `media_disk` in Settings > Storage only affects new uploads. Existing files stay where they are until you migrate them.

## Supported disks

`local`, `do` (DigitalOcean Spaces), `hetzner`, `r2` (Cloudflare R2), `s3`. Any direction works: `hetzner` to `do`, `local` to `r2`, `do` to `s3`, and so on. The Settings screen lists only these five; the CLI accepts any disk defined in `config('filesystems.disks')`.

## What moves

- Every `media` row, including rows in the trash.
- All collections (files, avatars, editor uploads, ...).
- Generated conversions and responsive images of each row.

## What does not move

- Public-disk files outside Media Library, such as the logo and favicon.
- Backups (`backup.destination.disks`) and exports.
- Absolute URLs you pasted into user content (rich text and similar). Those keep pointing at the old host and must be rewritten by you.

## The guarantee

- Each object is read from the source and hashed with SHA-256. The copy written to the target is **read back** and hashed again; the sizes are also compared with `media.size`. The S3 ETag is never trusted.
- A row's `disk` / `conversions_disk` is flipped only after **all** of its objects verified. One problem leaves that row on the source and the run continues.
- The source is **never** deleted by a migration run. Deleting it is a separate, explicit CLI step (see below).

## Requirements

- **Queue (UI only).** The Settings screen runs the migration as a queued job, so the default queue connection must not be `sync`; the screen refuses to start otherwise. Run a worker. The CLI needs no queue.
- **Temp disk space.** Objects are streamed through a temporary file during copy and verification; keep free space for your largest file.
- **Target credentials.** Configure the target in Settings > Storage first. A missing bucket or key, or a failed write probe, stops the run before anything is copied.
- **Private to public is refused.** When the source disk is not public and the target disk is public, the run is refused before it starts: moving would publish private files.
- **Queue `retry_after` above 300.** A migration job may run for up to 300 seconds. Keep the queue connection's `retry_after` above that, otherwise a long chunk is handed to a second worker and the run is marked `failed` (rerunning resumes it).
- **Restart long-running workers.** Starting a migration switches `media_disk` to the target. Queue workers that were already running keep the old value until `php artisan queue:restart`; anything they upload meanwhile shows up in `remaining_on_source`. A run also records where its disks pointed when it started: if a disk's bucket, endpoint, region, access key or public/private visibility differs afterwards (a worker still holding the old values), the run is marked `failed` instead of copying to the old location. Restart the workers and start it again. While a run is active, Settings > Storage refuses to change the bucket, endpoint, region or access key of a disk the run uses.
- Only one run is active at a time. Starting the same pair again resumes the active run; a different pair is refused until the active one ends. The CLI and a queue worker driving the same run take turns row by row; a CLI interrupted mid-row (Ctrl-C) can make the next resume wait up to 10 minutes.

## Runbook

1. Configure the target credentials in Settings > Storage.
2. Migrate, from the UI (Settings > Storage) or the CLI:

   ```bash
   php artisan sk:storage-migrate --from=hetzner --to=do
   ```

3. Rerun until the report shows `remaining_on_source = 0`. A rerun resumes and only touches rows still on the source.
4. Verify the target:

   ```bash
   php artisan sk:storage-migrate --verify=do
   ```

5. Keep the source for some days. Watch for missing files in the app.
6. Preview the purge, then run it:

   ```bash
   php artisan sk:storage-purge-source --source=hetzner --target=do --dry-run
   php artisan sk:storage-purge-source --source=hetzner --target=do
   ```

Purging is CLI-only and is the only destructive step. It refuses to run while any media row (trash included) still points at the source, or when there is no completed `--verify` of the target newer than the last migration. It deletes object by object, only when the target holds the same key with the same size and the same SHA-256 (both copies are read in full, also on `--dry-run`); it never empties a bucket or a directory. Each delete takes the run lock on its own and re-checks that no new migration run was created since the purge started; it stops deleting as soon as one was. It always asks for confirmation (also with `--force`), so it cannot run unattended. `--dry-run` writes and deletes one probe file on the source, so it needs write access there. See [Artisan Commands](./artisan-commands.md#skstorage-migrate) for the flags.

### Rollback

While the source still exists, migrate back the other way:

```bash
php artisan sk:storage-migrate --from=do --to=hetzner
```

After the source has been purged there is nothing to roll back to; restore from a backup.

## Status meanings

| Status | Meaning | Remedy |
| --- | --- | --- |
| `migrated` | All objects copied, verified, row flipped. | None. |
| `skipped` | Row is already on the target, nothing to do. | None. |
| `missing_source` | An object the row needs is not on the source. | Rebuild it with `php artisan media-library:regenerate --ids=<id>` (conversions), then rerun. An original that is gone must be restored from a backup. |
| `mismatch` | The read-back hash or size differs from the source, or the target key already holds a different file of another media row (collections outside `files` share one folder per owner; `docs.a` and `docs/a`, or model classes with the same short name, share one too). | Rerun. For a key owned by another row, rename one of the two files first. |
| `changed_concurrently` | The row changed while it was being copied. | Rerun. |
| `failed` | An I/O or provider error on this row, including a target key that exists but cannot be read (it is never overwritten). | Fix the cause (credentials, network, quota), then rerun. |
| `verified` | `--verify` found every object of the row on the disk, and the original's size matches `media.size`. | None. |

Run statuses: `pending`, `running`, `completed`, `completed_with_errors`, `failed`. The CLI exits `0` only for `completed`.

## Related

- [Artisan Commands](./artisan-commands.md)
- [File Manager](./file-manager.md)
- [Settings](./settings.md)
