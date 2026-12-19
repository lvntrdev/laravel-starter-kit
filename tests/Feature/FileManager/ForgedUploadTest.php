<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\FileManager\Actions\UploadFileAction;
use Lvntr\StarterKit\Domain\FileManager\DTOs\FileManagerContextDTO;
use Lvntr\StarterKit\Domain\Media\Actions\UploadMediaAction;
use Lvntr\StarterKit\Exceptions\DomainRuleException;
use Lvntr\StarterKit\Traits\HasMediaCollections;
use Spatie\MediaLibrary\HasMedia;

/*
|--------------------------------------------------------------------------
| A forged UploadedFile never reaches media-library (GHSA-3f3j-v7xc-j26j)
|--------------------------------------------------------------------------
|
| DomainRuleException is the kit's own guard; media-library >= 11.23.15 would
| throw FileIsNotValid instead, so these fail when the guard is removed.
|
*/

class ForgedUploadOwner extends Model implements HasMedia
{
    use HasMediaCollections;

    protected $table = 'test_owners';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';
}

beforeEach(function (): void {
    Schema::create('test_owners', function (Blueprint $table): void {
        $table->uuid('id')->primary();
    });

    $this->owner = (new ForgedUploadOwner)->forceFill(['id' => (string) Str::uuid()]);
    $this->owner->save();

    $this->secret = tempnam(sys_get_temp_dir(), 'sk-secret');
    file_put_contents($this->secret, 'secret');

    // Not in test mode: is_uploaded_file() is false, as for a forged upload.
    $this->forged = new UploadedFile($this->secret, 'a.txt', 'text/plain', UPLOAD_ERR_OK, false);
});

afterEach(fn () => @unlink($this->secret));

it('refuses a forged file in syncMediaCollection and keeps the existing media', function (): void {
    $this->owner->syncMediaCollection('attachments', [UploadedFile::fake()->create('old.pdf', 1, 'application/pdf')]);

    expect(fn () => $this->owner->fresh()->syncMediaCollection('attachments', [$this->forged]))
        ->toThrow(DomainRuleException::class);

    expect($this->owner->media()->count())->toBe(1)
        ->and(file_exists($this->secret))->toBeTrue();
});

it('refuses a forged file in UploadMediaAction', function (): void {
    $request = Request::create('/', 'POST');
    $request->files->set('avatar', $this->forged);
    app()->instance('request', $request);

    expect(fn () => app(UploadMediaAction::class)->execute($this->owner, $request, 'avatar'))
        ->toThrow(DomainRuleException::class);

    expect($this->owner->media()->count())->toBe(0)
        ->and(file_exists($this->secret))->toBeTrue();
});

it('stores nothing of a FileManager batch that contains a forged file', function (): void {
    $context = new FileManagerContextDTO('test', null, $this->owner, ForgedUploadOwner::class, $this->owner->id);

    expect(fn () => app(UploadFileAction::class)->execute($context, [UploadedFile::fake()->create('ok.pdf', 1, 'application/pdf'), $this->forged]))
        ->toThrow(DomainRuleException::class);

    expect($this->owner->media()->count())->toBe(0)
        ->and(file_exists($this->secret))->toBeTrue();
});
