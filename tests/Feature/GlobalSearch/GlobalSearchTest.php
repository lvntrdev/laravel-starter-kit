<?php

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Gate;
use Lvntr\StarterKit\Domain\GlobalSearch\GlobalSearchRegistry;
use Lvntr\StarterKit\Domain\GlobalSearch\KitSearchProviders;
use Lvntr\StarterKit\Facades\GlobalSearch;

/*
|--------------------------------------------------------------------------
| Cmd+K record search — registry and endpoint
|--------------------------------------------------------------------------
|
| The kit's own `users` and `roles` providers need App\Models\User, which this
| suite must not load (see UserExportTest). Their visibility rule is covered by
| the source contract at the end of this file.
|
*/

class GlobalSearchTestUser extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];
}

beforeEach(function (): void {
    GlobalSearch::forget('users');
    GlobalSearch::forget('roles');

    $this->abilities = [];
    Gate::before(fn ($user, string $ability): bool => in_array($ability, $this->abilities, true));

    $this->ayse = GlobalSearchTestUser::query()->create([
        'name' => 'Ayse', 'email' => 'ayse@example.test', 'password' => 'x',
    ])->refresh();
});

function orderProvider(string $title = 'Order 1'): Closure
{
    return static fn (string $term): array => [['title' => "{$title} {$term}", 'url' => '/orders/1']];
}

it('runs a provider only for a user who holds its permission', function (): void {
    GlobalSearch::register('orders', 'orders.read', orderProvider(), 'Orders', 'pi pi-box');
    $this->actingAs($this->ayse);

    $this->getJson(route('global-search.query', ['q' => 'abc']))->assertOk()->assertJsonPath('data', []);

    $this->abilities = ['orders.read'];
    $this->getJson(route('global-search.query', ['q' => 'abc']))->assertOk()->assertJsonPath('data', [[
        'key' => 'orders',
        'label' => 'Orders',
        'items' => [['title' => 'Order 1 abc', 'subtitle' => null, 'url' => '/orders/1', 'icon' => 'pi pi-box']],
    ]]);
});

it('hands the provider the signed-in user', function (): void {
    GlobalSearch::register('mine', null, static fn (string $term, $user): array => [
        ['title' => $user->email, 'url' => '/'],
    ]);

    $this->actingAs($this->ayse)->getJson(route('global-search.query', ['q' => 'abc']))
        ->assertJsonPath('data.0.items.0.title', 'ayse@example.test');
});

it('runs nothing for a text below the minimum length', function (): void {
    GlobalSearch::register('orders', null, static fn () => throw new RuntimeException('must not run'));

    expect(app(GlobalSearchRegistry::class)->search(' a ', $this->ayse))->toBe([]);
});

it('keeps the other groups when one provider fails, and caps the rows', function (): void {
    GlobalSearch::register('broken', null, static fn () => throw new RuntimeException('down'));
    GlobalSearch::register('many', null, static fn (): array => array_fill(0, 20, ['title' => 'x', 'url' => '/']));

    $groups = app(GlobalSearchRegistry::class)->search('abc', $this->ayse);

    expect(array_column($groups, 'key'))->toBe(['many'])
        ->and($groups[0]['items'])->toHaveCount(GlobalSearchRegistry::LIMIT);
});

it('lets the app replace a provider', function (): void {
    GlobalSearch::register('orders', null, orderProvider('Old'));
    GlobalSearch::register('orders', null, orderProvider('New'));

    expect(app(GlobalSearchRegistry::class)->search('abc', $this->ayse)[0]['items'][0]['title'])->toBe('New abc');
});

it('rejects guests', function (): void {
    $this->getJson(route('global-search.query', ['q' => 'abc']))->assertUnauthorized();
});

it('narrows the kit\'s user provider with the rule of the users table', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3).'/src/Domain/GlobalSearch/KitSearchProviders.php');

    expect(preg_match_all('/User::query\(\)/', $source))->toBe(1)
        ->and($source)->toContain('UserDatatableQuery::applyVisibilityScope(User::query(), $actor)')
        ->and($source)->toContain("register('users', 'users.read'")
        ->and($source)->toContain("register('roles', 'roles.read'");
});

it('matches roles by name and label, not by locale key', function (): void {
    expect(KitSearchProviders::matches('yonetici sis', 'system_admin Sistem Yöneticisi'))->toBeTrue()
        ->and(KitSearchProviders::matches('ADMIN', 'system_admin Sistem Yöneticisi'))->toBeTrue()
        ->and(KitSearchProviders::matches('en', 'admin Admin'))->toBeFalse();
});
