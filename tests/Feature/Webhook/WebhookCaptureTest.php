<?php

/*
|--------------------------------------------------------------------------
| Outgoing webhooks — from an event to a stored delivery
|--------------------------------------------------------------------------
|
| The kit's real write paths on the shipped App\Models\User, against the
| shipped migration. No outer test transaction, so a commit is a real commit.
| Every value that must never leave the app starts with `sentinel-`.
|
*/

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Domain\Auth\Actions\RegisterUserAction;
use App\Domain\Auth\DTOs\RegisterDTO;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as OtherGuardUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Lvntr\StarterKit\Domain\Role\Actions\CreateRoleAction;
use Lvntr\StarterKit\Domain\Role\Actions\DeleteRoleAction;
use Lvntr\StarterKit\Domain\Role\Actions\UpdateRoleAction;
use Lvntr\StarterKit\Domain\Role\DTOs\RoleDTO;
use Lvntr\StarterKit\Domain\User\Actions\CreateUserAction;
use Lvntr\StarterKit\Domain\User\Actions\DeleteUserAction;
use Lvntr\StarterKit\Domain\User\Actions\UpdateUserAction;
use Lvntr\StarterKit\Domain\User\DTOs\UserDTO;
use Lvntr\StarterKit\Domain\Webhook\Jobs\DeliverWebhookJob;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;
use Lvntr\StarterKit\Domain\Webhook\WebhookDispatcher;
use Lvntr\StarterKit\Facades\WebhookEvents;
use Lvntr\StarterKit\Support\Encryption\DataCrypt;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;
use Lvntr\StarterKit\Tests\Stubs\TestMedia;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

require_once dirname(__DIR__).'/Passkeys/PasskeyHttpTestCase.php';

foreach ([
    RoleEnum::class => '/Enums/RoleEnum.php',
    Role::class => '/Models/Role.php',
    RegisterDTO::class => '/Domain/Auth/DTOs/RegisterDTO.php',
    RegisterUserAction::class => '/Domain/Auth/Actions/RegisterUserAction.php',
    UpdateUserProfileInformation::class => '/Actions/Fortify/UpdateUserProfileInformation.php',
] as $class => $path) {
    if (! class_exists($class) && ! enum_exists($class)) {
        require_once dirname(__DIR__, 3).'/stubs/app'.$path;
    }
}

// Same guarded alias as AuthFeatureGatingTest.
if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

uses(PasskeyHttpTestCase::class);

const WHC_USER_EVENTS = ['user.created', 'user.updated', 'user.deleted'];

const WHC_ROLE_EVENTS = ['role.created', 'role.updated', 'role.deleted'];

function whcMigration(): object
{
    return require dirname(__DIR__, 3).'/database/migrations/2026_12_23_100000_create_sk_webhook_tables.php';
}

/** @param  list<string>  $events */
function whcEndpoint(array $events, bool $active = true): WebhookEndpoint
{
    return WebhookEndpoint::query()->create([
        'name' => 'Receiver',
        'url' => 'https://hooks.example.test/in',
        'secret' => WebhookEndpoint::newSecret(),
        'events' => $events,
        'is_active' => $active,
    ]);
}

/** @return Collection<int, array{type: string, timestamp: string, data: array<string, mixed>}> */
function whcBodies(): Collection
{
    return WebhookDelivery::query()->orderBy('id')->pluck('payload')
        ->map(fn (string $body): array => json_decode($body, true, flags: JSON_THROW_ON_ERROR));
}

/** Saved without an event, so that a test only sees the rows it is about. */
function whcUser(string $email = 'ada@webhook.test', ?string $role = null): User
{
    $user = User::withoutEvents(fn (): User => User::query()->create([
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => $email,
        'password' => 'sentinel-password',
        'status' => 'active',
    ]));

    if ($role !== null) {
        $user->assignRole($role);
    }

    return $user->refresh();
}

/** @param  array<string, mixed>  $changes */
function whcAdminEdit(User $user, array $changes): void
{
    app(UpdateUserAction::class)->execute($user, UserDTO::fromArray([
        'first_name' => $user->first_name,
        'last_name' => $user->last_name,
        'email' => $user->email,
        'status' => $user->status,
        ...$changes,
    ]));
}

beforeEach(function (): void {
    // Capture only: on the `sync` driver the delivery would be sent right here.
    Queue::fake([DeliverWebhookJob::class]);
    whcMigration()->up();

    Schema::table('roles', function (Blueprint $table): void {
        $table->json('display_name')->nullable();
        $table->string('group')->nullable();
        $table->string('color')->nullable();
    });
    config()->set('permission.models.role', Role::class);

    foreach (['user', 'editor'] as $role) {
        Role::query()->create(['name' => $role, 'guard_name' => 'web']);
    }
});

it('stores one row per active endpoint subscribed to the event', function (): void {
    $first = whcEndpoint(['user.deleted', 'order.paid']);
    $second = whcEndpoint(['order.paid']);
    whcEndpoint(['order.paid'], active: false);
    whcEndpoint(['order.paid_late']);
    WebhookEvents::register('order.paid', 'test.order-paid', fn (int $id): array => ['id' => $id, 'url' => 'https://x.test/ü']);

    $this->travelTo('2026-12-23 10:00:00');
    Event::dispatch('test.order-paid', [7]);

    $rows = WebhookDelivery::query()->with('endpoint')->orderBy('id')->get();
    $body = '{"type":"order.paid","timestamp":"2026-12-23T10:00:00Z","data":{"id":7,"url":"https://x.test/ü"}}';

    expect($rows->pluck('endpoint_id')->all())->toBe([$first->id, $second->id])
        ->and($rows->pluck('payload')->unique()->all())->toBe([$body])
        ->and($rows->pluck('event')->unique()->all())->toBe(['order.paid'])
        ->and($rows->pluck('uuid')->unique())->toHaveCount(2)
        ->and($rows[0]->id)->toBeInt()
        ->and($rows[0]->status)->toBe(WebhookDelivery::STATUS_PENDING)
        ->and($rows[0]->attempts)->toBe(0)
        ->and($rows[0]->endpoint->is($first))->toBeTrue();
});

it('hands every stored row to the dispatcher, past one that fails', function (): void {
    Exceptions::fake();
    $dispatcher = new class extends WebhookDispatcher
    {
        /** @var list<string> */
        public array $uuids = [];

        public function dispatch(WebhookDelivery $delivery): void
        {
            $this->uuids[] = $delivery->uuid;

            throw new RuntimeException('queue is down');
        }
    };
    app()->instance(WebhookDispatcher::class, $dispatcher);
    whcEndpoint(['user.deleted']);
    whcEndpoint(['user.deleted']);

    whcUser()->delete();

    expect($dispatcher->uuids)->toBe(WebhookDelivery::query()->orderBy('id')->pluck('uuid')->all())->toHaveCount(2);
    Exceptions::assertReportedCount(2);
});

it('writes after the commit and nothing after a rollback', function (): void {
    whcEndpoint(WHC_USER_EVENTS);
    $user = whcUser();

    DB::beginTransaction();
    $user->update(['first_name' => 'Grace']);
    DB::rollBack();
    expect(WebhookDelivery::query()->count())->toBe(0);

    DB::beginTransaction();
    $user->refresh()->update(['first_name' => 'Grace']);
    expect(WebhookDelivery::query()->count())->toBe(0);
    DB::commit();
    expect(WebhookDelivery::query()->count())->toBe(1);
});

it('stores the data as it was when the event was raised', function (): void {
    whcEndpoint(['order.paid']);
    WebhookEvents::register('order.paid', 'test.order-paid', fn (object $order): array => ['order' => $order]);
    $order = (object) ['total' => 10];

    DB::transaction(function () use ($order): void {
        Event::dispatch('test.order-paid', [$order]);
        $order->total = 99;
    });

    expect(whcBodies()->sole()['data'])->toBe(['order' => ['total' => 10]]);
});

it('keeps a failure away from the caller', function (Closure $payload): void {
    Exceptions::fake();
    whcEndpoint(['order.paid']);
    WebhookEvents::register('order.paid', 'test.order-paid', $payload);

    $result = DB::transaction(function (): string {
        Event::dispatch('test.order-paid');

        return 'done';
    });

    expect($result)->toBe('done')->and(WebhookDelivery::query()->count())->toBe(0);
    Exceptions::assertReportedCount(1);
})->with([
    'throws' => [fn () => fn () => throw new RuntimeException('broken payload')],
    'throws after the commit' => [fn () => fn () => fn () => throw new RuntimeException('broken payload')],
    'cannot be encoded' => [fn () => fn () => ['name' => "\xB1\x31"]],
]);

it('leaves user operations working before the tables are migrated', function (): void {
    whcMigration()->down();
    Exceptions::fake();
    $user = whcUser(role: 'user');

    whcAdminEdit($user, ['first_name' => 'Grace', 'role' => 'editor']);

    expect($user->fresh()->first_name)->toBe('Grace')->and($user->roles()->pluck('name')->all())->toBe(['editor']);
    Exceptions::assertReported(QueryException::class);
});

it('skips an event whose payload is null', function (): void {
    whcEndpoint(['order.paid']);
    WebhookEvents::register('order.paid', 'test.order-paid', fn (): ?array => null);

    Event::dispatch('test.order-paid');

    expect(WebhookDelivery::query()->count())->toBe(0);
});

it('listens once when a key is registered again and drops the events left out', function (): void {
    whcEndpoint(['order.paid']);
    WebhookEvents::register('order.paid', ['test.order-paid', 'test.order-settled'], fn (): array => ['version' => 1]);
    WebhookEvents::register('order.paid', ['test.order-paid', 'test.order-paid'], fn (): array => ['version' => 2]);

    Event::dispatch('test.order-paid');
    Event::dispatch('test.order-settled');

    expect(whcBodies()->sole()['data'])->toBe(['version' => 2]);
});

it('lists the kit events with a translated label and an app event with its own', function (): void {
    WebhookEvents::register('order.paid', 'test.order-paid', fn (): array => []);
    WebhookEvents::register('order.sent', 'test.order-sent', fn (): array => [], 'Shipped');

    app()->setLocale('en');
    expect(WebhookEvents::all())->toBe([
        ['key' => 'user.created', 'label' => 'User created'],
        ['key' => 'user.updated', 'label' => 'User updated'],
        ['key' => 'user.deleted', 'label' => 'User deleted'],
        ['key' => 'role.created', 'label' => 'Role created'],
        ['key' => 'role.updated', 'label' => 'Role updated'],
        ['key' => 'role.deleted', 'label' => 'Role deleted'],
        ['key' => 'order.paid', 'label' => 'Order Paid'],
        ['key' => 'order.sent', 'label' => 'Shipped'],
    ]);

    app()->setLocale('tr');
    expect(WebhookEvents::all()[0]['label'])->toBe('Kullanıcı oluşturuldu');
});

it('refuses a malformed key', function (string $key): void {
    WebhookEvents::register($key, 'test.event', fn (): array => []);
})->with(['order', 'Order.paid', 'order.', 'order paid.x', "order.paid\n", 'a.'.str_repeat('b', 99)])
    ->throws(InvalidArgumentException::class);

it('reports a user created by an admin and one who registered', function (): void {
    whcEndpoint(WHC_USER_EVENTS);

    $admin = app(CreateUserAction::class)->execute(UserDTO::fromArray([
        'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@webhook.test', 'password' => 'sentinel-password', 'role' => 'editor',
    ]));

    // As CreateNewUser does: no status, a second save for the verification date.
    $registered = User::query()->create([
        'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => 'grace@webhook.test', 'password' => 'sentinel-password',
    ]);
    $registered->forceFill(['email_verified_at' => now()])->save();
    $registered->assignRole('user');
    event(new Registered($registered));

    // The account of another guard is not a user of the kit.
    event(new Registered(new OtherGuardUser));

    expect(whcBodies()->pluck('type')->all())->toBe(['user.created', 'user.created'])
        ->and(whcBodies()->pluck('data')->all())->toBe([
            ['id' => $admin->id, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@webhook.test', 'status' => 'active', 'roles' => ['editor']],
            ['id' => $registered->id, 'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => 'grace@webhook.test', 'status' => 'active', 'roles' => ['user']],
        ]);
});

it('reports an API registration with email verification on or off', function (array $features): void {
    config()->set('fortify.features', $features);
    whcEndpoint(WHC_USER_EVENTS);

    if (! Schema::hasColumn('settings', 'encrypted')) {
        Schema::table('settings', fn (Blueprint $table) => $table->boolean('encrypted')->default(false));
    }

    // With verification off a token follows, which needs Passport; it is not installed here.
    rescue(fn () => app(RegisterUserAction::class)->execute(RegisterDTO::fromArray([
        'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => 'grace@webhook.test', 'password' => 'sentinel-password',
    ])), report: false);

    expect(whcBodies()->pluck('type')->all())->toBe(['user.created'])
        ->and(whcBodies()->first()['data']['roles'])->toBe(['user']);
})->with([
    'on' => [[Features::emailVerification()]],
    'off' => [[]],
]);

it('reports a profile edit once', function (): void {
    whcEndpoint(WHC_USER_EVENTS);
    $user = whcUser();

    app(UpdateUserProfileInformation::class)->update($user, [
        'first_name' => 'Grace', 'last_name' => 'Lovelace', 'email' => $user->email, 'timezone' => 'Europe/Istanbul',
    ]);

    expect(whcBodies()->sole())->toMatchArray(['type' => 'user.updated'])
        ->and(whcBodies()->sole()['data']['first_name'])->toBe('Grace')
        ->and(whcBodies()->sole()['data']['changed'])->toBe(['first_name']);
});

it('reports an admin edit once, with the role it ends up with', function (array $changes, array $roles, array $changed): void {
    whcEndpoint(WHC_USER_EVENTS);

    whcAdminEdit(whcUser(role: 'user'), $changes);

    $data = whcBodies()->sole()['data'];
    expect($data['roles'])->toBe($roles)->and($data['changed'])->toBe($changed);
})->with([
    'name' => [['first_name' => 'Grace'], ['user'], ['first_name']],
    'name and role' => [['first_name' => 'Grace', 'role' => 'editor'], ['editor'], ['first_name', 'roles']],
    'role' => [['role' => 'editor'], ['editor'], ['roles']],
    'role and password' => [['role' => 'editor', 'password' => 'sentinel-new'], ['editor'], ['roles']],
    'status' => [['status' => 'inactive'], ['user'], ['status']],
]);

it('still reports a role change on an instance that was saved before', function (): void {
    whcEndpoint(WHC_USER_EVENTS);
    $user = whcUser(role: 'user');

    whcAdminEdit($user, ['first_name' => 'Grace']);
    whcAdminEdit($user, ['role' => 'editor']);

    expect(whcBodies()->pluck('data.changed')->all())->toBe([['first_name'], ['roles']]);
});

it('ignores a change to a field that is not sent', function (): void {
    whcEndpoint(WHC_USER_EVENTS);

    whcAdminEdit(whcUser(role: 'user'), ['password' => 'sentinel-new', 'timezone' => 'Europe/Istanbul', 'role' => 'user']);

    expect(WebhookDelivery::query()->count())->toBe(0);
});

it('reports a delete once, single or in bulk', function (): void {
    whcEndpoint(WHC_USER_EVENTS);
    $users = collect(['a', 'b', 'c'])->map(fn (string $name): User => whcUser("{$name}@webhook.test", 'user'));

    app(DeleteUserAction::class)->execute($users[0]);

    // The bulk endpoint loads a collection and deletes each item through the same action.
    User::query()->get()->each(fn (User $user) => app(DeleteUserAction::class)->execute($user));

    expect(whcBodies()->pluck('type')->unique()->all())->toBe(['user.deleted'])
        ->and(whcBodies()->pluck('data.id')->sort()->values()->all())->toBe($users->pluck('id')->sort()->values()->all())
        ->and(whcBodies()->pluck('data.roles')->all())->toBe([['user'], ['user'], ['user']]);
});

it('reports a force delete only when the user was not in the trash yet', function (): void {
    // A force delete also removes the user's media.
    config()->set('media-library.media_model', TestMedia::class);
    (require dirname(__DIR__, 3).'/database/migrations/2026_03_08_205445_create_media_table.php')->up();
    Schema::table('media', fn (Blueprint $table) => $table->softDeletes());

    whcEndpoint(WHC_USER_EVENTS);
    [$trashed, $live] = [whcUser('a@webhook.test'), whcUser('b@webhook.test')];

    $trashed->delete();
    $trashed->forceDelete();
    $live->forceDelete();

    expect(whcBodies()->pluck('data.id')->all())->toBe([$trashed->id, $live->id]);
});

it('reports the life of a role', function (): void {
    whcEndpoint(WHC_ROLE_EVENTS);
    Permission::query()->create(['name' => 'users.read', 'guard_name' => 'web']);

    $role = app(CreateRoleAction::class)->execute(new RoleDTO('author', ['en' => 'Author']));
    app(UpdateRoleAction::class)->execute($role, new RoleDTO('author', ['en' => 'Author'], ['users.read']));
    app(DeleteRoleAction::class)->execute($role);

    $base = ['id' => $role->id, 'name' => 'author', 'display_name' => ['en' => 'Author']];
    expect(whcBodies()->pluck('type')->all())->toBe(WHC_ROLE_EVENTS)
        ->and(whcBodies()->pluck('data')->all())->toBe([
            [...$base, 'permissions' => []],
            [...$base, 'permissions' => ['users.read'], 'changed' => ['permissions']],
            $base,
        ]);
});

it('reports the events of the ejected User and Role domains', function (): void {
    // sk:install ejects both by default, and their actions then raise App\Domain classes.
    // Here those names are aliases of the package's own, so copies stand in for them.
    $raise = function (string $event, mixed ...$arguments): void {
        [$domain, , $class] = explode('\\', $event);
        $source = file_get_contents(dirname(__DIR__, 3)."/src/Domain/{$domain}/Events/{$class}.php");
        eval(str_replace(['<?php', "Lvntr\\StarterKit\\Domain\\{$domain}\\"], ['', "WhcEjected\\{$domain}\\"], $source));

        Event::dispatch("App\\Domain\\{$event}", [new ("WhcEjected\\{$event}")(...$arguments)]);
    };

    whcEndpoint([...WHC_USER_EVENTS, ...WHC_ROLE_EVENTS]);
    $user = whcUser(role: 'editor');
    $role = Role::query()->where('name', 'editor')->sole();

    $raise('User\Events\UserCreated', $user, ['editor']);
    $raise('User\Events\UserUpdated', $user, ['role'], ['editor']);
    $raise('Role\Events\RoleCreated', $role, ['users.read']);
    $raise('Role\Events\RoleUpdated', $role, ['permissions'], []);

    expect(whcBodies()->pluck('type')->all())->toBe(['user.created', 'user.updated', 'role.created', 'role.updated'])
        ->and(whcBodies()->pluck('data.changed')->all())->toBe([null, ['roles'], null, ['permissions']]);
});

it('never sends a password, two-factor or token value', function (): void {
    whcEndpoint([...WHC_USER_EVENTS, ...WHC_ROLE_EVENTS]);
    $user = whcUser(role: 'user');
    $user->forceFill([
        'two_factor_secret' => 'sentinel-2fa',
        'two_factor_recovery_codes' => 'sentinel-codes',
        'remember_token' => 'sentinel-token',
        'first_name' => 'Grace',
    ])->save();
    event(new Registered($user));
    whcAdminEdit($user, ['role' => 'editor', 'password' => 'sentinel-new']);
    $hash = $user->fresh()->password;
    $user->delete();

    $bodies = WebhookDelivery::query()->pluck('payload');

    expect($bodies)->toHaveCount(4)
        ->and($bodies->implode("\n"))->not->toContain('sentinel-')->not->toContain($hash)
        ->and(whcBodies()->flatMap(fn (array $body): array => array_keys($body['data']))->unique()->sort()->values()->all())
        ->toBe(['changed', 'email', 'first_name', 'id', 'last_name', 'roles', 'status']);
});

it('keeps the secret as ciphertext and out of the serialized model', function (): void {
    $endpoint = whcEndpoint(['user.created']);
    $secret = $endpoint->secret;
    $stored = DB::table('sk_webhook_endpoints')->value('secret');

    expect($secret)->toMatch('#^whsec_[A-Za-z0-9+/]{43}=$#')
        ->and($stored)->not->toContain($secret)
        ->and(DataCrypt::decryptString($stored))->toBe($secret)
        ->and($endpoint->fresh()->secret)->toBe($secret)
        ->and($endpoint->fresh()->toArray())->not->toHaveKey('secret')
        ->and(WebhookEndpoint::newSecret())->not->toBe($secret);
});

it('purges the deliveries past the retention and keeps the younger ones', function (): void {
    $endpoint = whcEndpoint(['user.created']);
    $row = fn (int $days): array => [
        'uuid' => (string) Str::uuid7(), 'endpoint_id' => $endpoint->id, 'event' => 'user.created', 'payload' => '{}', 'created_at' => now()->subDays($days),
    ];
    DB::table('sk_webhook_deliveries')->insert($row(29));
    // More than one chunk.
    foreach (array_chunk(array_map(fn (): array => $row(31), range(1, 1001)), 200) as $rows) {
        DB::table('sk_webhook_deliveries')->insert($rows);
    }

    // As a published config without the block reads.
    config()->set('starter-kit.webhooks', null);
    $this->artisan('webhooks:purge')->expectsOutputToContain('Purged 1001 ')->assertSuccessful();
    expect(DB::table('sk_webhook_deliveries')->count())->toBe(1);

    // A retention of zero still keeps a day.
    DB::table('sk_webhook_deliveries')->insert($row(0));
    config()->set('starter-kit.webhooks.retention_days', 0);
    $this->artisan('webhooks:purge')->assertSuccessful();
    expect(DB::table('sk_webhook_deliveries')->count())->toBe(1);
});

it('schedules the purge for an app whose console.php does not, and only once', function (): void {
    $schedule = app(Schedule::class);
    $start = fn (string $command) => event(new CommandStarting($command, new ArrayInput([]), new NullOutput));
    $purges = fn (): array => array_values(array_filter(
        $schedule->events(),
        fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'webhooks:purge'),
    ));

    $start('migrate');
    expect($purges())->toBe([]);

    $start('schedule:run');
    $start('schedule:run');
    expect(array_filter($schedule->events(), fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'datatable:purge-exports')))->toHaveCount(1)
        ->and($purges())->toHaveCount(1)
        ->and($purges()[0]->expression)->toBe('0 0 * * *')
        ->and($purges()[0]->withoutOverlapping)->toBeTrue();
});

it('leaves the purge line of the app alone', function (): void {
    $schedule = app(Schedule::class);
    $schedule->command('webhooks:purge')->weekly();
    $schedule->command('datatable:purge-exports')->weekly();

    event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));

    expect($schedule->events())->toHaveCount(2)->and($schedule->events()[0]->expression)->toBe('0 0 * * 0');
});

it('removes the deliveries of a deleted endpoint', function (): void {
    DB::statement('PRAGMA foreign_keys = ON');
    $endpoint = whcEndpoint(['user.deleted']);
    whcUser()->delete();
    expect(WebhookDelivery::query()->count())->toBe(1);

    $endpoint->delete();
    expect(WebhookDelivery::query()->count())->toBe(0);
});
