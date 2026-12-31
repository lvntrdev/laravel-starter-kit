# Backups and Failed Jobs

Two tabs under **Settings**: **Backups** (`?tab=backups`) takes, downloads and deletes backups, and **Failed jobs** (`?tab=failed_jobs`) retries or deletes queued work that did not finish. Only `system_admin` sees them. No migration and no new permission is needed.

Every backup start, download and delete, and every retry and delete of a failed job, is written to the activity log. All of these actions are blocked while you are [signed in as another user](impersonation.md).

## Backups

The screen works with [`spatie/laravel-backup`](https://github.com/spatie/laravel-backup). The kit does not require it. Without the package the tab shows the install commands.

### Installing the package

A new app:

```bash
php artisan sk:install --modules=backup
```

An app that is already installed:

```bash
composer require spatie/laravel-backup
php artisan vendor:publish --tag=backup-config
```

Then:

1. Set the disks and the notification address in `config/backup.php`.
2. Run a queue worker. **Back up now** is off while `queue.default` runs jobs inside the web request or does not keep them (`sync`, `deferred`, `background`, `null`). A backup takes minutes and would be cut off there.
3. Open **Settings > Backups** and press **Back up now**. The status is refreshed every 5 seconds while the backup runs. One backup runs at a time.

The worker and the web app must share the cache store, which holds the status of the last run.

### Dump binaries

The package dumps the database with the client tool of your database. Install it on the server that runs the queue worker (and the scheduler):

| Database | Binary |
| --- | --- |
| MySQL | `mysqldump` |
| MariaDB (`mariadb` driver) | `mariadb-dump` |
| PostgreSQL | `pg_dump` |
| SQLite | `sqlite3` |

If the binary is not on the `PATH` of the worker, set its folder on the connection in `config/database.php`:

```php
'dump' => ['dump_binary_path' => '/usr/local/mysql/bin'],
```

### The archive holds your keys

With the default `config/backup.php`, an archive holds the whole project folder, **including `.env`**, and the database dump. Anyone who has the file has the application's keys. For that reason download and delete ask for your password again.

Encrypt the archives with a password in `.env`:

```dotenv
BACKUP_ARCHIVE_PASSWORD=use-a-long-random-value
```

`config/backup.php` reads it as `'password' => env('BACKUP_ARCHIVE_PASSWORD')`. If your published config is missing that line, add it under `backup`.

After adding or changing the password, rebuild any cached configuration with `php artisan config:cache` on the servers that run the app, worker or scheduler. Then restart the backup queue worker. For `queue:work`, run `php artisan queue:restart`. For Horizon, run `php artisan horizon:terminate`. If you started the process by hand, start it again after it exits. Wait until the worker is running with the new configuration before starting a backup.

Keep the password somewhere outside the server. You need it to open the encrypted archive and recover the `.env` inside it. Archives made before encryption took effect stay unencrypted. If your unzip tool cannot open an encrypted archive, use 7-Zip.

### Disks

`backup.backup.destination.disks` lists where archives go. The default is the `local` disk, which a standard Laravel app keeps private.

- Never use the `public` disk or another publicly readable place.
- A backup on the same server is lost with the server. Add a remote disk (for example `s3`) from `config/filesystems.php`, with a private bucket.
- With more than one web server, or a worker on another server, use a disk all of them reach.

The list shows the `.zip` files in the `{backup.name}` folder of each disk, the newest 200 in total across all disks. `backup.backup.name` follows `APP_NAME` by default, so archives made under an old name are no longer listed. A disk that cannot be read shows a warning and the other disks are still listed. Downloads are streamed through the application, never through a temporary storage URL. An archive can be downloaded one minute after it was last written to, so that a backup that is still being copied, for example a scheduled one, is not saved half finished. For an `s3` disk, set `'stream_reads' => true` in `config/filesystems.php`; without it the server fetches the whole archive before the download starts.

The panel does not delete old backups on its own. The package's `backup:clean` command does that.

### Scheduling

There is no schedule screen. Add the command to `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('backup:run --isolated')->daily();
Schedule::command('backup:clean')->daily();
```

Keep `--isolated`: a scheduled backup and one started from the panel then share a lock and do not run at the same time. A panel backup that finds the lock taken is reported as failed. After a backup that was cut off, the lock can take up to an hour to clear. The lock never lasts longer than an hour, so if your backups take longer, do not start one from the panel close to the scheduled time.

`sk:doctor --only=backup-status` reports the age of the newest archive.

### Notifications

The package sends mail after a backup, whether it was started from the panel or by the scheduler. Set the recipient in `config/backup.php`; the published default is a placeholder:

```php
'notifications' => [
    'mail' => [
        'to' => 'ops@your-domain.com',
    ],
],
```

Edit the key inside the file; do not replace the other `notifications` settings.

### Configuration

| Key | Env | Default | Meaning |
| --- | --- | --- | --- |
| `starter-kit.backups.timeout` | `STARTER_KIT_BACKUP_TIMEOUT` | `3600` | Seconds a backup started from the panel may take. A run that is still open after that is shown as failed |
| `starter-kit.backups.queue` | `STARTER_KIT_BACKUP_QUEUE` | `null` | Queue the backup job is pushed to. `null` is the connection's default queue |

Disks, sources, archive password and notifications are the package's own settings in `config/backup.php`.

### A queue of its own

A worker that is taking a backup runs nothing else until it ends. To keep other jobs moving, give backups their own queue and worker:

```dotenv
STARTER_KIT_BACKUP_QUEUE=backups
```

```bash
php artisan queue:work --queue=backups
```

Without that worker the backup stays at "Waiting in the queue".

A backup that has started is never run again by the queue, whatever the connection's `retry_after` is: a second delivery of the same job ends without doing anything. If the worker is killed during a backup, the tab shows it as running until `starter-kit.backups.timeout` has passed and then as failed, and the job may not appear under **Failed jobs**. Start a new backup then.

### Restoring

There is no restore button. Restore by hand:

1. Download the archive and unzip it (with `BACKUP_ARCHIVE_PASSWORD` if you set one).
2. Import the dump from the `db-dumps` folder with your database's client (`mysql`, `mariadb`, `psql` or `sqlite3`).
3. Copy back the files you need. Keep the `APP_KEY` and `DATA_ENCRYPTION_KEY` of the `.env` in the archive, or the encrypted values in the database cannot be read.

Try a restore before you need one.

### Turning the endpoints off

An empty `routes/web/backup-route.php` file stops the kit from registering the backup routes. The tab stays visible but cannot do anything.

## Failed jobs

The tab lists failed jobs with their name, connection, queue, date and error. You can filter by queue, open the full error text, and retry or delete one job or all of them. The stored payload is never shown, and the error text has personal data masked.

### Supported drivers

The screen reads the table named by `queue.failed.table` (on `queue.failed.database`). `queue.failed.driver` must be `database-uuids` (the Laravel default) or `database`. With `dynamodb`, `file` or `null`, or while the table is missing, the tab says why it cannot show anything.

This is about where failures are **stored**. Jobs queued on Redis or SQS also write their failures to this table.

### Jobs that cannot be retried

The retry button is disabled when a retry would lose the job:

- The job's connection uses the `sync`, `deferred`, `background` or `null` driver. These keep nothing that is pushed to them, and `queue:retry` would still delete the record.
- The connection is no longer configured, or it is a `failover` connection with one of those drivers among its members.
- The stored job cannot be read.
- The connection was switched to Redis after the job was stored by another driver.

Such rows can only be deleted.

### Retry all and delete all

Both act on the jobs counted in the confirmation, whatever the queue filter shows. A job that fails after the count was taken is left alone.

- **Retry all** takes at most 500 jobs, oldest first, and reports how many were skipped and how many remain. Press it again for the rest. It stops at the first job that cannot be queued and shows why.
- **Delete all** cannot be undone.

A retried job goes back to the queue before its record is removed. If the process dies in between, the job can run twice, so keep your jobs safe to repeat.

### Jobs with their own screen

Some kit jobs keep their own state, such as webhook deliveries and storage migrations. Retrying them here may end without doing anything. Use their screens: [Settings > Webhooks](webhooks.md) and [storage migration](storage-migration.md). Start a backup again from the Backups tab.

### Horizon

With Laravel Horizon the tab still works, because Laravel also writes failed jobs to the table. It does not replace the Horizon dashboard: throughput, workers and Horizon's own failed-job list stay there.

### Health check

`php artisan sk:doctor --only=failed-jobs` warns when a job failed in the last 24 hours.

### Turning the endpoints off

An empty `routes/web/failed-job-route.php` file stops the kit from registering the failed job routes. The tab stays visible but cannot do anything.
