<?php

/*
|--------------------------------------------------------------------------
| Activity log payload — list and detail
|--------------------------------------------------------------------------
|
| The list used to serialize the raw `causer` and `subject` models. With two
| or more causers on a page, App\Models\User's appended `avatar_url` lazy
| loaded `media` per user: a LazyLoadingViolationException while strict models
| are on (every environment but production) and an N+1 in production. It also
| sent every visible column of whatever model was logged.
|
*/

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\ActivityLog\Queries\ActivityLogDatatableQuery;
use Lvntr\StarterKit\Http\Controllers\Admin\ActivityLogController;
use Lvntr\StarterKit\Tests\TestCase;
use Spatie\Activitylog\Models\Activity;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

uses(TestCase::class);

if (! class_exists(User::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Models/User.php';
}

beforeEach(function (): void {
    Schema::create('users', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('first_name');
        $table->string('last_name');
        $table->string('email');
        $table->string('status')->default('active');
        $table->softDeletes();
        $table->timestamps();
    });

    Schema::create('media', function (Blueprint $table): void {
        $table->id();
        $table->uuidMorphs('model');
        $table->uuid()->nullable();
        $table->string('collection_name');
        $table->unsignedInteger('order_column')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });

    Schema::create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableUuidMorphs('subject', 'subject');
        $table->string('event')->nullable();
        $table->nullableUuidMorphs('causer', 'causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });

    foreach (['ada', 'bob'] as $name) {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id, 'first_name' => $name, 'last_name' => 'X', 'email' => "{$name}@x.test",
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('activity_log')->insert([
            'log_name' => 'default', 'description' => 'updated', 'event' => 'updated',
            'subject_type' => User::class, 'subject_id' => $id,
            'causer_type' => User::class, 'causer_id' => $id,
            'attribute_changes' => json_encode(['attributes' => ['status' => 'active']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    config(['media-library.media_model' => Media::class]);

    Model::shouldBeStrict();
});

afterEach(fn () => Model::shouldBeStrict(false));

it('lists activities of several causers under strict models without serializing the related models', function (): void {
    app()->instance('request', Request::create('/activity-logs/dt-api'));
    DB::enableQueryLog();

    $rows = collect(app(ActivityLogDatatableQuery::class)->response()->toResponse(request())->getData(true)['data']['data']);

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('causer.email')->sort()->values()->all())->toBe(['ada@x.test', 'bob@x.test'])
        ->and(array_keys($rows[0]['causer']))->toBe(['id', 'name', 'email'])
        ->and($rows[0])->not->toHaveKey('subject')
        ->and($rows[0]['attribute_changes']['attributes']['status'])->toBe('active')
        ->and(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], '"media"')))->toHaveCount(0);
});

it('returns the same trimmed causer in the detail payload', function (): void {
    $response = app(ActivityLogController::class)->show(Activity::query()->firstOrFail());
    $data = $response->toResponse(request())->getData(true)['data'];

    expect($data['causer'])->toHaveKeys(['id', 'name', 'email'])->toHaveCount(3)
        ->and($data)->not->toHaveKey('subject')
        ->and($data['event'])->toBe('updated');
});
