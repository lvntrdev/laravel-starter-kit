<?php

namespace Lvntr\StarterKit\Http\Requests\Admin\Settings;

use App\Models\User;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\Support\StorageDisks;
use Throwable;

class UpdateStorageSettingsRequest extends FormRequest
{
    /** Kit disk → stored settings prefix (the names diverge for `do` and `s3`). */
    private const PROVIDER_PREFIX = ['do' => 'spaces', 's3' => 'aws', 'hetzner' => 'hetzner', 'r2' => 'r2'];

    /** Fields that decide where a disk writes (StorageDisks::fingerprint() material). */
    private const LOCATION_FIELDS = ['key', 'region', 'bucket', 'endpoint'];

    /** @var array<string, mixed>|null */
    private ?array $storedStorage = null;

    /**
     * Whoever sets a disk's address or keys decides where every new file and
     * backup goes, so everything but the choice of the active disk is for
     * `system_admin` and asks for a recent password. The check is here because
     * the route file belongs to the application.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        if (! ($user?->can('settings.update') ?? false)) {
            return false;
        }

        if (! $this->hasAny(array_diff(array_keys($this->rules()), ['media_disk']))) {
            return true;
        }

        if (! $user instanceof User || ! $user->hasRole('system_admin')) {
            return false;
        }

        $refusal = app(RequirePassword::class)->handle($this, fn (): null => null);

        if ($refusal !== null) {
            throw new HttpResponseException($refusal);
        }

        return true;
    }

    /**
     * The form shows endpoint/URL inputs behind a fixed `https://` addon, so
     * a scheme-less host arrives here; add the scheme before `url` validation.
     */
    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['spaces', 'aws', 'hetzner', 'r2'] as $provider) {
            foreach (['endpoint', 'url'] as $field) {
                $key = "{$provider}_{$field}";
                $value = $this->input($key);

                if (is_string($value)) {
                    $normalized[$key] = self::normalizeUrl($value);
                }
            }
        }

        $this->merge($normalized);
    }

    private static function normalizeUrl(string $value): ?string
    {
        $value = rtrim(trim($value), '/');

        if ($value !== '' && ! preg_match('#^[a-z][a-z0-9+.-]*://#i', $value)) {
            $value = 'https://'.$value;
        }

        return $value === '' ? null : $value;
    }

    /**
     * Partial payloads: a provider tab sends only its own fields, a disk
     * activation only `media_disk`. Absent keys are left as stored
     * (StorageSettingsDTO writes only the submitted keys); after() judges
     * the merged result.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'media_disk' => [
                'sometimes',
                'required',
                'string',
                Rule::in(StorageDisks::KIT),
            ],
            'spaces_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            'spaces_secret' => ['sometimes', 'nullable', 'string', 'max:255'],
            'spaces_region' => ['sometimes', 'nullable', 'string', 'max:50'],
            'spaces_bucket' => ['sometimes', 'nullable', 'string', 'max:255'],
            'spaces_endpoint' => ['sometimes', 'nullable', 'url', 'max:255'],
            'spaces_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'aws_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            'aws_secret' => ['sometimes', 'nullable', 'string', 'max:255'],
            'aws_region' => ['sometimes', 'nullable', 'string', 'max:50'],
            'aws_bucket' => ['sometimes', 'nullable', 'string', 'max:255'],
            'aws_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'aws_endpoint' => ['sometimes', 'nullable', 'url', 'max:255'],
            'hetzner_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hetzner_secret' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hetzner_region' => ['sometimes', 'nullable', 'string', 'max:50'],
            'hetzner_bucket' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hetzner_endpoint' => ['sometimes', 'nullable', 'url', 'max:255'],
            'hetzner_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'r2_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            'r2_secret' => ['sometimes', 'nullable', 'string', 'max:255'],
            'r2_bucket' => ['sometimes', 'nullable', 'string', 'max:255'],
            'r2_endpoint' => ['sometimes', 'nullable', 'url', 'max:255'],
            'r2_url' => ['sometimes', 'nullable', 'url', 'max:255'],
        ];
    }

    /**
     * Checks on the settings as they will be once this save lands: the
     * submitted fields merged over the stored ones.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->refuseUnusableActiveDisk($validator),
            fn (Validator $validator) => $this->refuseMovingMigratingDisks($validator),
        ];
    }

    /**
     * New uploads must land on a usable disk (StorageDisks::isConfigured()
     * on the resulting values): an activation is refused on `media_disk`,
     * a provider save that clears the active disk's bucket or access key
     * on the cleared field.
     */
    private function refuseUnusableActiveDisk(Validator $validator): void
    {
        $activates = $this->exists('media_disk');

        if ($activates && $validator->errors()->has('media_disk')) {
            return;
        }

        $disk = $activates ? $this->input('media_disk') : $this->currentMediaDisk();

        if (! is_string($disk)) {
            return;
        }

        $config = config("filesystems.disks.{$disk}");

        if (! is_array($config)) {
            if ($activates) {
                $validator->errors()->add('media_disk', __('sk-setting.storage.disk_not_configured'));
            }

            return;
        }

        $prefix = self::PROVIDER_PREFIX[$disk] ?? null;

        // A provider-only save of another disk is not judged by the state
        // of the active one.
        if ($prefix === null || ($config['driver'] ?? null) !== 's3' || (! $activates && ! $this->submitsProvider($prefix))) {
            return;
        }

        foreach (StorageDisks::requiredFields($disk) as $field) {
            if (! filled($this->resultingValue($disk, $prefix, $field))) {
                $activates
                    ? $validator->errors()->add('media_disk', __('sk-setting.storage.disk_not_configured'))
                    : $validator->errors()->add("{$prefix}_{$field}", __('sk-setting.storage.active_disk_unusable'));

                return;
            }
        }
    }

    /**
     * A queue worker keeps the disk config it booted with, so the location
     * of a disk an active migration or verify run reads or writes is not
     * changed under it: the worker would keep copying to the old place
     * while new requests resolve the flipped rows against the new one.
     */
    private function refuseMovingMigratingDisks(Validator $validator): void
    {
        try {
            $run = StorageMigrationRun::query()->active()->orderBy('id')->first(['from_disk', 'to_disk']);
        } catch (Throwable) {
            // The run table is not migrated yet: no run can be active.
            return;
        }

        if ($run === null) {
            return;
        }

        // New uploads would land back on the disk the run is emptying.
        if ($this->exists('media_disk') && $this->input('media_disk') !== $this->currentMediaDisk()) {
            $validator->errors()->add('media_disk', __('sk-setting.storage.media_disk_in_migration'));
        }

        foreach (array_unique(array_filter([$run->from_disk, $run->to_disk], 'is_string')) as $disk) {
            $prefix = self::PROVIDER_PREFIX[$disk] ?? null;

            if ($prefix === null) {
                continue;
            }

            foreach (self::LOCATION_FIELDS as $field) {
                if ($this->exists("{$prefix}_{$field}") && $this->resultingValue($disk, $prefix, $field) !== $this->currentValue($disk, $prefix, $field)) {
                    $validator->errors()->add("{$prefix}_{$field}", __('sk-setting.storage.disk_in_migration'));
                }
            }
        }
    }

    private function submitsProvider(string $prefix): bool
    {
        foreach (['key', 'secret', 'region', 'bucket', 'endpoint', 'url'] as $field) {
            if ($this->exists("{$prefix}_{$field}")) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a disk field resolves to after this save. The settings provider
     * applies only non-empty stored values over the env config, so a cleared
     * field falls back to env — which this request still sees only while no
     * value is stored over it; otherwise it is unknown and taken as empty.
     */
    private function resultingValue(string $disk, string $prefix, string $field): ?string
    {
        $name = "{$prefix}_{$field}";

        if (! $this->exists($name)) {
            return $this->currentValue($disk, $prefix, $field);
        }

        $submitted = $this->input($name);

        if (is_string($submitted) && trim($submitted) !== '') {
            return $submitted;
        }

        // A blank secret is never written (StorageSettingsDTO keeps the stored one).
        if ($field === 'secret') {
            return $this->currentValue($disk, $prefix, $field);
        }

        return filled($this->stored()[$name] ?? null) ? null : $this->currentValue($disk, $prefix, $field);
    }

    /** What a disk field resolves to now: the stored value over the env config. */
    private function currentValue(string $disk, string $prefix, string $field): ?string
    {
        $value = $this->stored()["{$prefix}_{$field}"] ?? null;
        $value = filled($value) ? $value : config("filesystems.disks.{$disk}.{$field}");

        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        // Compared with a submitted endpoint, which prepareForValidation()
        // normalized the same way.
        return $field === 'endpoint' ? self::normalizeUrl((string) $value) : (string) $value;
    }

    private function currentMediaDisk(): mixed
    {
        $stored = $this->stored()['media_disk'] ?? null;

        return filled($stored) ? $stored : config('media-library.disk_name');
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        return $this->storedStorage ??= app(SettingService::class)->getGroup('storage');
    }
}
