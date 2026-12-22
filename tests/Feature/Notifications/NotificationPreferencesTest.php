<?php

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Facades\NotificationTypes;

/*
|--------------------------------------------------------------------------
| Notification preferences — an opt-out per registered type and channel
|--------------------------------------------------------------------------
|
| Drives the real NotificationSender, so a veto is proven by what is (not)
| delivered. Tables are built by running the shipped migrations.
|
*/

class PreferenceTestUser extends Authenticatable
{
    use Notifiable;

    protected $table = 'users';

    protected $guarded = [];
}

class PreferenceTestOrder extends Notification
{
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast', 'mail'];
    }

    public function toArray(object $notifiable): array
    {
        return ['title' => 'New order'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->line('New order');
    }
}

/** Never registered: stands for a password reset. */
class PreferenceTestCritical extends PreferenceTestOrder {}

function preferenceMigrations(): array
{
    return array_map(
        static fn (string $name): object => require __DIR__."/../../../database/migrations/{$name}.php",
        ['2026_12_05_100000_create_notifications_table', '2026_12_22_110000_create_notification_opt_outs_table'],
    );
}

function prefUser(string $name): PreferenceTestUser
{
    return PreferenceTestUser::query()->create([
        'name' => $name,
        'email' => strtolower($name).'@example.test',
        'password' => 'x',
    ])->refresh();
}

/** @return list<string> the channels that got past the veto */
function deliveredChannels(PreferenceTestUser $user, Notification $notification): array
{
    $sent = [];
    Event::listen(NotificationSent::class, function ($event) use (&$sent): void {
        $sent[] = $event->channel;
    });
    $user->notifyNow($notification);

    return $sent;
}

beforeEach(function (): void {
    config()->set('mail.default', 'array');
    config()->set('broadcasting.default', 'null');
    foreach (preferenceMigrations() as $migration) {
        $migration->up();
    }
    NotificationTypes::register('orders', PreferenceTestOrder::class, 'Orders', 'A new order came in');
});

afterEach(function (): void {
    foreach (preferenceMigrations() as $migration) {
        $migration->down();
    }
});

it('delivers on every channel until the user opts out', function (): void {
    expect(deliveredChannels(prefUser('Ayse'), new PreferenceTestOrder))->toBe(['database', 'broadcast', 'mail']);
});

it('returns the matrix and stores only what was sent', function (): void {
    $ayse = prefUser('Ayse');

    $this->actingAs($ayse)->getJson(route('notifications.preferences'))
        ->assertOk()
        ->assertJsonPath('data', [[
            'key' => 'orders',
            'label' => 'Orders',
            'description' => 'A new order came in',
            'channels' => ['database' => true, 'mail' => true],
        ]]);

    $this->putJson(route('notifications.preferences.save'), ['preferences' => ['orders' => ['mail' => false]]])
        ->assertOk()
        ->assertJsonPath('data.0.channels', ['database' => true, 'mail' => false]);
    $this->putJson(route('notifications.preferences.save'), ['preferences' => ['orders' => ['database' => false]]])
        ->assertJsonPath('data.0.channels', ['database' => false, 'mail' => false]);
    $this->putJson(route('notifications.preferences.save'), ['preferences' => ['orders' => ['mail' => true]]])
        ->assertJsonPath('data.0.channels', ['database' => false, 'mail' => true]);
});

it('drops a muted channel; the live push follows the panel choice', function (array $choice, array $delivered): void {
    $ayse = prefUser('Ayse');
    $bob = prefUser('Bob');
    $this->actingAs($ayse)->putJson(route('notifications.preferences.save'), ['preferences' => ['orders' => $choice]])->assertOk();

    expect(deliveredChannels($ayse, new PreferenceTestOrder))->toBe($delivered)
        ->and(deliveredChannels($bob, new PreferenceTestOrder))->toBe(['database', 'broadcast', 'mail']);
})->with([
    'mail off' => [['mail' => false], ['database', 'broadcast']],
    'panel off' => [['database' => false], ['mail']],
]);

it('never mutes a notification or channel that is not registered', function (): void {
    NotificationTypes::register('orders', PreferenceTestOrder::class, channels: ['mail']);
    $ayse = prefUser('Ayse');

    $this->actingAs($ayse)->putJson(route('notifications.preferences.save'), ['preferences' => [
        'orders' => ['database' => false],
        'critical' => ['mail' => false],
    ]])->assertOk()->assertJsonPath('data.0.channels', ['mail' => true]);

    $this->assertDatabaseCount('notification_opt_outs', 0);
    expect(deliveredChannels($ayse, new PreferenceTestCritical))->toBe(['database', 'broadcast', 'mail']);
});

it('still sends when the preference table is missing', function (): void {
    Schema::drop('notification_opt_outs');

    expect(deliveredChannels(prefUser('Ayse'), new PreferenceTestOrder))->toBe(['database', 'broadcast', 'mail']);
});

it('leaves the veto of the app\'s own listener in place', function (): void {
    Event::listen(NotificationSending::class, fn ($event): ?bool => $event->channel === 'mail' ? false : null);

    expect(deliveredChannels(prefUser('Ayse'), new PreferenceTestOrder))->toBe(['database', 'broadcast']);
});

it('rejects guests and malformed choices', function (): void {
    $this->getJson(route('notifications.preferences'))->assertUnauthorized();
    $this->putJson(route('notifications.preferences.save'), [])->assertUnauthorized();

    $this->actingAs(prefUser('Ayse'))
        ->putJson(route('notifications.preferences.save'), ['preferences' => ['orders' => ['mail' => 'maybe']]])
        ->assertUnprocessable();
});

it('refuses a type key or channel it cannot store or control', function (array $arguments): void {
    NotificationTypes::register(...$arguments);
})->with([
    'key with a dot' => [['orders.new', PreferenceTestOrder::class]],
    'unknown channel' => [['orders', PreferenceTestOrder::class, null, null, ['sms']]],
])->throws(InvalidArgumentException::class);
