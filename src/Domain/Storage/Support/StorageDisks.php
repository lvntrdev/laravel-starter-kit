<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Support;

use Illuminate\Support\Arr;

/**
 * The media disks the kit ships and offers in Settings > Storage.
 * Single source for the settings validation rule and the migration UI.
 */
final class StorageDisks
{
    /** @var list<string> */
    public const KIT = ['local', 'do', 's3', 'hetzner', 'r2'];

    /**
     * The disk exists in `filesystems.disks`; an S3-compatible disk also
     * needs every requiredFields() value to be usable.
     */
    public static function isConfigured(string $disk): bool
    {
        $disks = config('filesystems.disks');

        if (! is_array($disks) || ! Arr::exists($disks, $disk) || ! is_array($disks[$disk])) {
            return false;
        }

        $config = $disks[$disk];

        if (($config['driver'] ?? null) !== 's3') {
            return true;
        }

        foreach (self::requiredFields($disk) as $field) {
            if (! filled($config[$field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Disk config keys an S3-compatible disk cannot work without.
     * Without a region the S3 client cannot be built; without an endpoint a
     * non-AWS provider resolves to an amazonaws.com host (R2's region is
     * fixed to `auto` on the disk).
     *
     * @return list<string>
     */
    public static function requiredFields(string $disk): array
    {
        return match ($disk) {
            'do', 'hetzner' => ['bucket', 'key', 'secret', 'region', 'endpoint'],
            'r2' => ['bucket', 'key', 'secret', 'endpoint'],
            's3' => ['bucket', 'key', 'secret', 'region'],
            default => ['bucket', 'key', 'secret'],
        };
    }

    /**
     * The config a disk is actually built from: a Laravel `scoped` disk is
     * followed to its parent (by name or inline array), inheriting the
     * parent's settings — `visibility` included — unless the scoped layer
     * overrides it (the outermost override wins, as in FilesystemManager).
     * Null when the disk, or a parent in its chain, is not configured.
     *
     * @return array<string, mixed>|null
     */
    public static function resolvedConfig(string $disk): ?array
    {
        $disks = config('filesystems.disks');
        $disks = is_array($disks) ? $disks : [];
        $config = $disks[$disk] ?? null;
        $prefixes = [];
        $visibility = null;

        for ($depth = 0; is_array($config) && ($config['driver'] ?? null) === 'scoped'; $depth++) {
            if ($depth >= 8) {
                return null;
            }

            $prefixes[] = (string) ($config['prefix'] ?? '');
            $visibility ??= $config['visibility'] ?? null;
            $parent = $config['disk'] ?? null;
            $config = is_string($parent) ? ($disks[$parent] ?? null) : $parent;
        }

        if (! is_array($config)) {
            return null;
        }

        if ($visibility !== null) {
            $config['visibility'] = $visibility;
        }

        if ($prefixes !== []) {
            $config['prefix'] = implode('/', array_filter([(string) ($config['prefix'] ?? ''), ...array_reverse($prefixes)], static fn (string $prefix): bool => $prefix !== ''));
        }

        return $config;
    }

    /**
     * Where and how the given disks write: a hash of the location-defining
     * keys of each resolved config (secrets excluded) plus its effective
     * public/non-public visibility, the distinction Preflight approved. A
     * queue worker keeps the config it booted with, so a run records this
     * at begin() and refuses to continue where it no longer matches.
     */
    public static function fingerprint(string ...$disks): string
    {
        $material = [];

        foreach ($disks as $disk) {
            $config = self::resolvedConfig($disk) ?? [];
            $location = Arr::only($config, [
                'driver', 'root', 'bucket', 'endpoint', 'region', 'prefix', 'key', 'use_path_style_endpoint',
            ]);
            $location['public'] = ($config['visibility'] ?? null) === 'public';
            ksort($location);
            $material[$disk] = $location;
        }

        return hash('sha256', (string) json_encode($material));
    }
}
