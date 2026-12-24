<?php

/*
|--------------------------------------------------------------------------
| Social account linked / unlinked → one `audit` row with the provider only
|--------------------------------------------------------------------------
*/

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Spatie\Activitylog\Models\Activity;

if (! class_exists(User::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Models/User.php';
}

const SAA_USER_ID = '019b0000-0000-7000-8000-000000000001';

beforeEach(function (): void {
    Schema::create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableUuidMorphs('subject');
        $table->string('event')->nullable();
        $table->nullableUuidMorphs('causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });

    // DatabaseTestCase may bring its own `users` table with an integer key.
    Schema::dropIfExists('users');
    Schema::create('users', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('email');
        $table->softDeletes();
    });

    Schema::create('sk_social_accounts', function (Blueprint $table): void {
        $table->id();
        $table->uuid('user_id');
        $table->string('provider', 32);
        $table->string('provider_user_id', 191);
        $table->string('email')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamps();
    });

    DB::table('users')->insert(['id' => SAA_USER_ID, 'email' => 'ada@example.test']);
    $this->user = User::query()->findOrFail(SAA_USER_ID);
    Auth::setUser($this->user);

    $this->link = fn (): SocialAccount => SocialAccount::query()->create([
        'user_id' => SAA_USER_ID,
        'provider' => 'google',
        'provider_user_id' => 'synthetic-provider-id',
        'email' => 'synthetic-link@example.test',
    ]);
});

it('writes one row per link and unlink, and none for a sign-in stamp', function (): void {
    $account = ($this->link)();
    $account->update(['last_used_at' => now()]);
    $account->delete();

    $rows = Activity::query()->orderBy('id')->get();

    expect($rows->map(fn (Activity $row): array => [$row->log_name, $row->event, $row->description])->all())->toBe([
        ['audit', 'created', 'Social account linked'],
        ['audit', 'deleted', 'Social account unlinked'],
    ]);

    foreach ($rows as $row) {
        expect($row->subject_id)->toBe(SAA_USER_ID)
            ->and($row->causer_id)->toBe(SAA_USER_ID)
            ->and($row->properties->all())->toBe(['provider' => 'google'])
            ->and(json_encode($row->getAttributes()))->not->toContain('synthetic-');
    }
});

it('writes no row when a password reset removes the links', function (): void {
    ($this->link)();
    Activity::query()->delete();

    event(new PasswordReset($this->user));

    expect(SocialAccount::query()->count())->toBe(0)
        ->and(Activity::query()->count())->toBe(0);
});
