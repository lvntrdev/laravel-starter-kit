<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToRetrieveMetadata;
use RuntimeException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Copies a batch of objects between two disks with rclone, in parallel, and
 * reports which keys are proven identical on both sides.
 *
 * Every file is downloaded from the source once. rclone has the target check
 * each upload by MD5 and removes a copy whose hash does not match; the size
 * and MD5 both buckets keep as metadata are then compared, without reading
 * the files again. `--ignore-existing` never writes over an object. Any key
 * not proven this way (error, difference, no hash for an object rclone did
 * not upload itself, rclone missing or too old) is left to MigrateMediaAction's
 * own copy, which also names the problem.
 *
 * Credentials travel in the process environment, not in the arguments, and
 * the server's own rclone.conf is not read.
 */
final class RcloneTransfer
{
    /** A queue worker's or PHP-FPM's PATH often lacks these. */
    private const EXTRA_DIRS = ['/usr/local/bin', '/usr/bin', '/opt/homebrew/bin', '/snap/bin'];

    /**
     * Path of the rclone binary; null when it is not installed or turned off
     * (`starter-kit.storage_migration.rclone` empty or false).
     */
    public static function binary(): ?string
    {
        $binary = config('starter-kit.storage_migration.rclone', 'rclone');

        if (! is_string($binary) || $binary === '') {
            return null;
        }

        if (str_contains($binary, '/')) {
            return @is_executable($binary) ? $binary : null;
        }

        return (new ExecutableFinder)->find($binary, null, self::EXTRA_DIRS);
    }

    /**
     * ponytail: a local target stays on the PHP copy, which applies the
     * disk's directory permissions; add it here if that path gets too slow.
     */
    public static function supports(string $from, string $to): bool
    {
        return self::binary() !== null
            && (StorageDisks::resolvedConfig($to)['driver'] ?? null) === 's3'
            && self::remote('SKSRC', $from) !== null
            && self::remote('SKDST', $to) !== null;
    }

    /**
     * @param  array<string, int|null>  $objects  key => size the source must have (null: any); an object
     *                                            that is missing or has another size is not copied
     * @param  float|null  $seconds  time all steps may take together; null for no limit
     * @return array<string, bool> keys proven equal on both disks; false when this call uploaded the
     *                             object, true when it was already there
     *
     * @throws RuntimeException when the time limit is reached
     */
    public function copy(string $from, string $to, array $objects, ?float $seconds = null): array
    {
        $binary = self::binary();
        $source = self::remote('SKSRC', $from);
        $target = self::remote('SKDST', $to);

        // The key list is line based.
        $keys = array_values(array_filter(array_map(strval(...), array_keys($objects)), static fn (string $key): bool => strpbrk($key, "\r\n") === false));

        if ($binary === null || $source === null || $target === null || $keys === []) {
            return [];
        }

        // An inherited RCLONE_* variable is a flag (RCLONE_NO_CHECK_DEST would
        // defeat --ignore-existing); false removes it from the child.
        $inherited = array_filter(
            array_map(strval(...), array_keys(getenv() + $_ENV + $_SERVER)),
            static fn (string $name): bool => str_starts_with($name, 'RCLONE_'),
        );
        $env = $source['env'] + $target['env'];
        $childEnv = $env + array_fill_keys($inherited, false);
        $started = microtime(true);

        $start = static function (string $command, array $arguments, array $keys) use ($binary, $childEnv, $seconds, $started): Process {
            $process = new Process([
                $binary, $command,
                '--config=',
                '--files-from-raw=-',
                '--no-traverse',
                '--no-unicode-normalization',
                '--transfers=16',
                '--checkers=32',
                '--buffer-size=4M',
                ...$arguments,
            ], null, $childEnv, implode("\n", $keys)."\n");
            $process->setTimeout($seconds === null ? null : max(1.0, $seconds - (microtime(true) - $started)));
            $process->start();

            return $process;
        };

        // Size and MD5 from the objects' metadata: one HEAD per key, no
        // directory listing. (A local source is hashed by reading the file.)
        $lookup = static fn (array $remote, array $keys): Process => $start('lsf', [
            $remote['path'], '--log-level=ERROR', '--recursive', '--files-only', '--format=shp', '--separator=;', '--hash=MD5',
        ], $keys);

        try {
            $sourceLookup = $lookup($source, $keys);
            $sourceLookup->wait();

            $wanted = self::parse($sourceLookup->getOutput());
            $keys = array_values(array_filter(
                $keys,
                static fn (string $key): bool => isset($wanted[$key]) && ($objects[$key] === null || $objects[$key] === $wanted[$key]['size']),
            ));

            if ($keys === []) {
                if (! $sourceLookup->isSuccessful()) {
                    self::warn($sourceLookup->getErrorOutput(), $env);
                }

                return [];
            }

            // A large file is copied in parallel parts as well. The log names
            // every object this process uploaded.
            $copy = $start('copy', [
                $source['path'], $target['path'], '--ignore-existing',
                '--multi-thread-cutoff=64M', '--multi-thread-streams=8',
                '--log-level=INFO', '--use-json-log', '--stats=0',
            ], $keys);
            $copy->wait();

            $result = $lookup($target, $keys);
            $result->wait();
        } catch (ProcessTimedOutException) {
            throw new RuntimeException('rclone did not finish this batch within the queue job\'s time limit. Finished copies are kept: start the migration again, or run `php artisan sk:storage-migrate` on the server, which has no time limit.');
        } catch (ExceptionInterface $e) {
            self::warn($e->getMessage(), $env);

            return [];
        }

        [$uploaded, $problems] = self::readLog($copy->getErrorOutput());

        if (! $copy->isSuccessful() || ! $result->isSuccessful()) {
            self::warn($problems."\n".$result->getErrorOutput(), $env);
        }

        $copied = self::parse($result->getOutput());
        $proven = [];

        foreach ($keys as $key) {
            $expected = $wanted[$key];
            $actual = $copied[$key] ?? null;

            if ($actual === null || $actual['size'] !== $expected['size']) {
                continue;
            }

            // Not every object has an MD5 (large uploads by other tools,
            // some encrypted buckets). Without one, only an object rclone
            // reports as uploaded, and so checked, by itself is accepted.
            $equal = $expected['md5'] !== null && $actual['md5'] !== null
                ? $expected['md5'] === $actual['md5']
                : isset($uploaded[$key]);

            if ($equal) {
                $proven[$key] = ! isset($uploaded[$key]);
            }
        }

        return self::visibleToApp($to, $proven, $copied);
    }

    /**
     * @return array{0: array<string, true>, 1: string} the uploaded keys, and the log without its informational lines
     */
    private static function readLog(string $log): array
    {
        $uploaded = [];
        $problems = [];

        foreach (explode("\n", $log) as $line) {
            $entry = json_decode($line, true);

            if (! is_array($entry)) {
                $problems[] = $line;
            } elseif (($entry['level'] ?? null) !== 'info') {
                $problems[] = trim(($entry['object'] ?? '').' '.($entry['msg'] ?? ''));
            } elseif (is_string($entry['object'] ?? null) && preg_match('/Copied \(new\)$/', (string) ($entry['msg'] ?? '')) === 1) {
                $uploaded[$entry['object']] = true;
            }
        }

        return [$uploaded, implode("\n", $problems)];
    }

    /**
     * Guards the mapping of remote(): the app must read the objects where
     * rclone wrote them. One key stands for the batch, since all share the
     * same location; keys with unusual characters, which rclone could
     * encode differently, are each asked for.
     *
     * @param  array<string, bool>  $proven
     * @param  array<string, array{size: int, md5: string|null}>  $copied
     * @return array<string, bool>
     */
    private static function visibleToApp(string $disk, array $proven, array $copied): array
    {
        $first = array_key_first($proven);

        foreach (array_keys($proven) as $key) {
            if ($key !== $first && preg_match('~^[\w./ -]+$~', (string) $key) === 1) {
                continue;
            }

            try {
                $visible = Storage::disk($disk)->size((string) $key) === $copied[$key]['size'];
            } catch (UnableToRetrieveMetadata) {
                $visible = false;
            }

            if ($visible) {
                continue;
            }

            if ($key === $first) {
                return [];
            }

            unset($proven[$key]);
        }

        return $proven;
    }

    /**
     * @return array<string, array{size: int, md5: string|null}> from `lsf --format=shp`
     */
    private static function parse(string $output): array
    {
        $objects = [];

        foreach (explode("\n", $output) as $line) {
            // The hash is empty, or a word, when the object has none.
            if (preg_match('/^(\d+);([0-9a-f]{32}|[A-Z]*);(.+)$/', $line, $match) === 1) {
                $objects[$match[3]] = ['size' => (int) $match[1], 'md5' => strlen($match[2]) === 32 ? $match[2] : null];
            }
        }

        return $objects;
    }

    /**
     * The rclone remote that addresses the same objects as the Laravel disk
     * (bucket + `root` + `prefix`), or null for a disk rclone cannot be
     * given faithfully.
     *
     * @return array{path: string, env: array<string, string>}|null
     */
    public static function remote(string $name, string $disk): ?array
    {
        $config = StorageDisks::resolvedConfig($disk);

        if ($config === null) {
            return null;
        }

        $variable = static fn (string $option): string => "RCLONE_CONFIG_{$name}_{$option}";
        $remote = strtolower($name).':';
        $root = rtrim((string) ($config['root'] ?? ''), '/');
        $prefix = rtrim((string) ($config['prefix'] ?? ''), '/');

        // rclone collapses these, Flysystem does not.
        if (str_starts_with($prefix, '/') || str_contains($root.'/'.$prefix, '//')) {
            return null;
        }

        if (($config['driver'] ?? null) === 'local') {
            return $root === '' ? null : [
                'path' => $remote.$root.'/'.($prefix === '' ? '' : $prefix.'/'),
                'env' => [$variable('TYPE') => 'local'],
            ];
        }

        // Custom `options` (encryption, storage class, ACL, ...) are applied
        // by Flysystem only.
        if (($config['driver'] ?? null) !== 's3' || ! empty($config['options']) || str_starts_with($root, '/')) {
            return null;
        }

        foreach (['bucket', 'key', 'secret'] as $field) {
            if (! filled($config[$field] ?? null)) {
                return null;
            }
        }

        $endpoint = (string) ($config['endpoint'] ?? '');
        $bucket = (string) $config['bucket'];
        $pathStyle = ! empty($config['use_path_style_endpoint']) || str_contains($bucket, '.');

        return [
            // The trailing slash keeps rclone from probing the prefix as an object.
            'path' => $remote.implode('/', array_filter([$bucket, $root, $prefix], static fn (string $part): bool => $part !== '')).'/',
            'env' => array_filter([
                $variable('TYPE') => 's3',
                $variable('PROVIDER') => match (true) {
                    $endpoint === '' => 'AWS',
                    str_contains($endpoint, 'digitaloceanspaces.com') => 'DigitalOcean',
                    str_contains($endpoint, 'r2.cloudflarestorage.com') => 'Cloudflare',
                    default => 'Other',
                },
                $variable('ACCESS_KEY_ID') => (string) $config['key'],
                $variable('SECRET_ACCESS_KEY') => (string) $config['secret'],
                $variable('SESSION_TOKEN') => (string) ($config['token'] ?? ''),
                $variable('REGION') => (string) ($config['region'] ?? ''),
                $variable('ENDPOINT') => $endpoint,
                $variable('FORCE_PATH_STYLE') => $pathStyle ? 'true' : 'false',
                // Same ACL Flysystem writes with: private unless the disk is public.
                $variable('ACL') => ($config['visibility'] ?? null) === 'public' ? 'public-read' : 'private',
                $variable('NO_CHECK_BUCKET') => 'true',
            ], static fn (string $value): bool => $value !== ''),
        ];
    }

    /**
     * @param  array<string, string>  $env
     */
    private static function warn(string $output, array $env): void
    {
        $credentials = array_filter(
            $env,
            static fn (string $name): bool => (bool) preg_match('/_(ACCESS_KEY_ID|SECRET_ACCESS_KEY|SESSION_TOKEN)$/', $name),
            ARRAY_FILTER_USE_KEY,
        );

        Log::warning('Storage migration: rclone reported a problem; unproven files are copied by the built-in engine.', [
            'output' => Str::limit(str_replace(array_values($credentials), '***', trim($output)), 2000),
        ]);
    }
}
