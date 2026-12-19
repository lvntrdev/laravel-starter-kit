<?php

/*
|--------------------------------------------------------------------------
| Settings — storage group partial saves and disk activation
|--------------------------------------------------------------------------
|
| Settings > Storage saves one provider tab at a time and activates a disk
| (`media_disk`) as a separate action, both through the same PUT endpoint.
| A tab save must not wipe another provider's credentials or move the active
| disk; activating a cloud disk is refused until it is configured (saved
| every StorageDisks::requiredFields() value, StorageDisks::isConfigured).
|
| Exercised the way the controller does (SettingsController::updateStorage):
| prepareForValidation → rules → validated() → StorageSettingsDTO →
| UpdateSettingsAction, after() hooks included. Helpers are prefixed `sps*` — Pest hoists file
| functions to global scope.
|
*/

use App\Models\Setting;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lvntr\StarterKit\Domain\Setting\Actions\UpdateSettingsAction;
use Lvntr\StarterKit\Domain\Setting\DTOs\StorageSettingsDTO;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateStorageSettingsRequest;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;

if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

/**
 * Validate a payload exactly as the request would (scheme normalization first).
 *
 * @param  array<string, mixed>  $data
 */
function spsValidator(array $data): Illuminate\Contracts\Validation\Validator
{
    $request = UpdateStorageSettingsRequest::create('/admin/settings/storage', 'PUT', $data);
    (new ReflectionMethod($request, 'prepareForValidation'))->invoke($request);

    return Validator::make($request->all(), $request->rules())->after($request->after());
}

/**
 * Validate then persist like SettingsController::updateStorage().
 *
 * @param  array<string, mixed>  $data
 */
function spsSubmit(array $data): void
{
    $validated = spsValidator($data)->validate();

    app(UpdateSettingsAction::class)->execute('storage', StorageSettingsDTO::fromArray($validated));
}

beforeEach(function (): void {
    config()->set('filesystems.disks.local', ['driver' => 'local', 'root' => storage_path('app')]);
    config()->set('filesystems.disks.do', ['driver' => 's3', 'bucket' => null, 'key' => null]);
    config()->set('filesystems.disks.r2', ['driver' => 's3', 'bucket' => null, 'key' => null]);

    // An install running on local with R2 credentials already saved.
    Setting::setGroup('storage', [
        'media_disk' => 'local',
        'r2_key' => 'r2-key',
        'r2_secret' => 'r2-secret',
        'r2_bucket' => 'r2-bucket',
        'r2_endpoint' => 'https://acc.r2.cloudflarestorage.com',
        'r2_url' => 'https://pub-abc.r2.dev',
    ]);
});

it('saves one provider without wiping another provider or the active disk', function (): void {
    spsSubmit([
        'spaces_key' => 'do-key',
        'spaces_secret' => 'do-secret',
        'spaces_region' => 'fra1',
        'spaces_bucket' => 'do-bucket',
        'spaces_endpoint' => 'fra1.digitaloceanspaces.com',
        'spaces_url' => 'do-bucket.fra1.digitaloceanspaces.com',
    ]);

    $stored = Setting::getGroup('storage');

    expect($stored['spaces_key'])->toBe('do-key')
        ->and($stored['spaces_secret'])->toBe('do-secret')
        ->and($stored['spaces_endpoint'])->toBe('https://fra1.digitaloceanspaces.com')
        ->and($stored['media_disk'])->toBe('local')
        ->and($stored['r2_key'])->toBe('r2-key')
        ->and($stored['r2_secret'])->toBe('r2-secret')
        ->and($stored['r2_bucket'])->toBe('r2-bucket')
        ->and($stored['r2_url'])->toBe('https://pub-abc.r2.dev')
        ->and($stored)->not->toHaveKey('aws_key');
});

it('keeps the stored secret when a provider is saved with an empty secret', function (): void {
    spsSubmit([
        'r2_key' => 'r2-key-rotated',
        'r2_secret' => '',
        'r2_bucket' => 'r2-bucket',
        'r2_endpoint' => 'acc.r2.cloudflarestorage.com',
        'r2_url' => 'pub-abc.r2.dev',
    ]);

    $stored = Setting::getGroup('storage');

    expect($stored['r2_key'])->toBe('r2-key-rotated')
        ->and($stored['r2_secret'])->toBe('r2-secret');
});

it('still writes a field the user cleared', function (): void {
    spsSubmit(['r2_url' => '']);

    expect(Setting::getGroup('storage')['r2_url'])->toBeNull();
});

it('refuses to activate a provider that is not configured', function (): void {
    $validator = spsValidator(['media_disk' => 'do']);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->keys())->toBe(['media_disk']);
});

it('activates a configured provider and touches nothing else', function (): void {
    config()->set('filesystems.disks.r2', ['driver' => 's3', 'bucket' => 'r2-bucket', 'key' => 'r2-key']);

    spsSubmit(['media_disk' => 'r2']);

    $stored = Setting::getGroup('storage');

    expect($stored['media_disk'])->toBe('r2')
        ->and($stored['r2_key'])->toBe('r2-key')
        ->and($stored['r2_secret'])->toBe('r2-secret')
        ->and($stored['r2_bucket'])->toBe('r2-bucket');
});

it('activates local storage', function (): void {
    Setting::setGroup('storage', ['media_disk' => 'r2']);

    spsSubmit(['media_disk' => 'local']);

    expect(Setting::getGroup('storage')['media_disk'])->toBe('local');
});

it('rejects an empty or unknown media disk', function (mixed $disk): void {
    $validator = spsValidator(['media_disk' => $disk]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->keys())->toBe(['media_disk']);
})->with([
    'empty' => [''],
    'unknown' => ['ftp'],
]);

/**
 * R2 saved and active: the disk config as SettingsServiceProvider would
 * have applied the stored values.
 */
function spsActivateR2(): void
{
    Setting::setGroup('storage', ['media_disk' => 'r2']);
    config()->set('filesystems.disks.r2', [
        'driver' => 's3',
        'bucket' => 'r2-bucket',
        'key' => 'r2-key',
        'endpoint' => 'https://acc.r2.cloudflarestorage.com',
    ]);
}

it('refuses a provider save that clears the active disk\'s bucket or access key', function (string $field): void {
    spsActivateR2();

    $validator = spsValidator(['r2_key' => 'r2-key', 'r2_bucket' => 'r2-bucket', $field => '']);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->keys())->toBe([$field]);
})->with(['r2_bucket', 'r2_key']);

it('refuses an activation that clears the disk\'s credentials in the same request', function (): void {
    config()->set('filesystems.disks.r2', ['driver' => 's3', 'bucket' => 'r2-bucket', 'key' => 'r2-key']);

    $validator = spsValidator(['media_disk' => 'r2', 'r2_key' => '']);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->keys())->toBe(['media_disk']);
});

it('activates a disk whose credentials arrive in the same request', function (): void {
    spsSubmit([
        'media_disk' => 'do',
        'spaces_key' => 'do-key',
        'spaces_secret' => 'do-secret',
        'spaces_bucket' => 'do-bucket',
        'spaces_region' => 'fra1',
        'spaces_endpoint' => 'fra1.digitaloceanspaces.com',
    ]);

    expect(Setting::getGroup('storage')['media_disk'])->toBe('do');
});

it('refuses to activate a provider missing the region or endpoint its S3 client needs', function (array $payload): void {
    $validator = spsValidator($payload);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->keys())->toBe(['media_disk']);
})->with([
    'spaces without region' => [['media_disk' => 'do', 'spaces_key' => 'k', 'spaces_secret' => 's', 'spaces_bucket' => 'b', 'spaces_endpoint' => 'fra1.digitaloceanspaces.com']],
    'spaces without endpoint' => [['media_disk' => 'do', 'spaces_key' => 'k', 'spaces_secret' => 's', 'spaces_bucket' => 'b', 'spaces_region' => 'fra1']],
    'r2 without endpoint' => [['media_disk' => 'r2', 'r2_endpoint' => '']],
]);

it('lets an inactive provider be cleared while another disk is active', function (): void {
    spsSubmit(['r2_bucket' => '', 'r2_key' => '']);

    // No ConvertEmptyStringsToNull here: the cleared value arrives as ''.
    expect(Setting::getGroup('storage')['r2_bucket'])->toBeEmpty();
});

it('refuses moving a disk an active migration uses, and allows everything else', function (): void {
    spsActivateR2();
    $run = StorageMigrationRun::query()->create([
        'mode' => StorageMigrationRun::MODE_MIGRATE,
        'from_disk' => 'local',
        'to_disk' => 'r2',
        'status' => StorageMigrationRun::STATUS_RUNNING,
    ]);

    $moved = spsValidator(['r2_key' => 'r2-key', 'r2_bucket' => 'other-bucket', 'r2_endpoint' => 'acc.r2.cloudflarestorage.com']);

    expect($moved->fails())->toBeTrue()
        ->and($moved->errors()->keys())->toBe(['r2_bucket']);

    // Unchanged location (scheme-less endpoint as the form sends it), a new
    // secret and public URL, another provider: nothing moves under the run.
    expect(spsValidator([
        'r2_key' => 'r2-key',
        'r2_secret' => 'rotated',
        'r2_bucket' => 'r2-bucket',
        'r2_endpoint' => 'acc.r2.cloudflarestorage.com',
        'r2_url' => 'cdn.example.test',
    ])->fails())->toBeFalse()
        ->and(spsValidator(['spaces_bucket' => 'do-bucket'])->fails())->toBeFalse();

    $run->update(['status' => StorageMigrationRun::STATUS_COMPLETED]);

    expect(spsValidator(['r2_key' => 'r2-key', 'r2_bucket' => 'other-bucket'])->fails())->toBeFalse();
});

it('requires a secret to activate a provider, stored or submitted', function (): void {
    $payload = ['media_disk' => 's3', 'aws_key' => 'k', 'aws_bucket' => 'b', 'aws_region' => 'eu-central-1'];

    expect(fn () => spsSubmit([...$payload, 'aws_secret' => '']))->toThrow(ValidationException::class);

    spsSubmit([...$payload, 'aws_secret' => 'aws-secret']);
    // Saving again with the never-prefilled secret left blank keeps the stored one.
    spsSubmit([...$payload, 'aws_secret' => '']);

    expect(Setting::getGroup('storage')['aws_secret'])->toBe('aws-secret');
});

it('refuses to switch the active disk while a migration runs', function (): void {
    spsActivateR2();
    $run = StorageMigrationRun::query()->create([
        'mode' => StorageMigrationRun::MODE_MIGRATE,
        'from_disk' => 'local',
        'to_disk' => 'r2',
        'status' => StorageMigrationRun::STATUS_RUNNING,
    ]);

    expect(spsValidator(['media_disk' => 'local'])->errors()->keys())->toBe(['media_disk'])
        ->and(spsValidator(['media_disk' => 'r2'])->fails())->toBeFalse();

    $run->update(['status' => StorageMigrationRun::STATUS_COMPLETED]);

    expect(spsValidator(['media_disk' => 'local'])->fails())->toBeFalse();
});
