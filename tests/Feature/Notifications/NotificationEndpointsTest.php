<?php

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Notification center endpoints — ownership is the guard
|--------------------------------------------------------------------------
|
| The vendor module mounts src/routes/notifications.php under
| web + auth + verified. Every query must be scoped to the signed-in user:
| another user's notification is a 404 and stays untouched. The table is
| built by running the shipped migration itself.
|
*/

class NotificationTestUser extends Authenticatable
{
    use Notifiable;

    protected $table = 'users';

    protected $guarded = [];
}

class NotificationTestPing extends Notification
{
    public function __construct(private string $title) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['title' => $this->title, 'url' => '/dashboard'];
    }
}

function notificationsMigration(): object
{
    return require __DIR__.'/../../../database/migrations/2026_12_05_100000_create_notifications_table.php';
}

function ntfUser(string $name): NotificationTestUser
{
    return NotificationTestUser::query()->create([
        'name' => $name,
        'email' => strtolower($name).'@example.test',
        'password' => 'x',
    ])->refresh();
}

beforeEach(function (): void {
    notificationsMigration()->up();
});

afterEach(function (): void {
    Schema::dropIfExists('notifications');
});

it('lists only the signed-in user\'s notifications, newest first, with unread count and pagination', function (): void {
    $ayse = ntfUser('Ayse');
    $bob = ntfUser('Bob');
    $ayse->notify(new NotificationTestPing('first'));
    $this->travel(1)->minutes();
    $ayse->notify(new NotificationTestPing('second'));
    $bob->notify(new NotificationTestPing('not yours'));

    $data = $this->actingAs($ayse)->getJson(route('notifications.list'))->assertOk()->json('data');

    expect(array_column(array_column($data['items'], 'data'), 'title'))->toBe(['second', 'first'])
        ->and($data['unread_count'])->toBe(2)
        ->and($data['pagination']['total'])->toBe(2)
        ->and($data['items'][0]['read_at'])->toBeNull();
});

it('caps per_page at 50', function (): void {
    $ayse = ntfUser('Ayse');

    $data = $this->actingAs($ayse)->getJson(route('notifications.list', ['per_page' => 500]))->json('data');

    expect($data['pagination']['per_page'])->toBe(50);
});

it('returns the unread count', function (): void {
    $ayse = ntfUser('Ayse');
    $ayse->notify(new NotificationTestPing('a'));
    ntfUser('Bob')->notify(new NotificationTestPing('b'));

    $this->actingAs($ayse)->getJson(route('notifications.unread-count'))
        ->assertOk()
        ->assertJsonPath('data.unread_count', 1);
});

it('marks one own notification as read', function (): void {
    $ayse = ntfUser('Ayse');
    $ayse->notify(new NotificationTestPing('a'));
    $ayse->notify(new NotificationTestPing('b'));
    $id = $ayse->notifications()->first()->id;

    $this->actingAs($ayse)->postJson(route('notifications.mark-read', $id))
        ->assertOk()
        ->assertJsonPath('data.unread_count', 1);

    expect($ayse->notifications()->whereKey($id)->first()->read_at)->not->toBeNull();
});

it('answers 404 for another user\'s notification and leaves it unread', function (): void {
    $ayse = ntfUser('Ayse');
    $bob = ntfUser('Bob');
    $bob->notify(new NotificationTestPing('private'));
    $bobsId = $bob->notifications()->first()->id;

    $this->actingAs($ayse)->postJson(route('notifications.mark-read', $bobsId))->assertNotFound();

    expect(DB::table('notifications')->where('id', $bobsId)->value('read_at'))->toBeNull();
});

it('marks all of the user\'s notifications read without touching anyone else\'s', function (): void {
    $ayse = ntfUser('Ayse');
    $bob = ntfUser('Bob');
    $ayse->notify(new NotificationTestPing('a'));
    $ayse->notify(new NotificationTestPing('b'));
    $bob->notify(new NotificationTestPing('c'));

    $this->actingAs($ayse)->postJson(route('notifications.mark-all-read'))
        ->assertOk()
        ->assertJsonPath('data.unread_count', 0);

    expect($ayse->unreadNotifications()->count())->toBe(0)
        ->and($bob->unreadNotifications()->count())->toBe(1);
});

it('rejects guests', function (): void {
    $this->getJson(route('notifications.list'))->assertUnauthorized();
    $this->postJson(route('notifications.mark-all-read'))->assertUnauthorized();
});

it('leaves an app-owned notifications table alone', function (): void {
    Schema::drop('notifications');
    Schema::create('notifications', function ($table): void {
        $table->uuid('id')->primary();
        $table->string('app_owned_marker')->nullable();
    });

    notificationsMigration()->up();
    notificationsMigration()->down();

    expect(Schema::hasColumn('notifications', 'app_owned_marker'))->toBeTrue();
});
