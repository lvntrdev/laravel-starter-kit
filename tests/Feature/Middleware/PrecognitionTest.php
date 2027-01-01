<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Precognition — a validation-only request never writes
|--------------------------------------------------------------------------
|
| Real requests through the router and the kit's own exception handler. Every
| controller body writes a row to `settings`, so "the body did not run" is a
| row count and not a flag.
|
*/

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Foundation\Configuration\Exceptions as ExceptionConfiguration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Exceptions\ApiExceptionHandler;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Http\Middleware\PreventDuringImpersonation;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Spatie\Permission\Models\Permission;

const PCG_URL = '/precognition-test';

const PCG_VALID = [
    'name' => 'Ada',
    'email' => 'ada@precognition.test',
    'title' => ['en' => 'Title', 'tr' => 'Baslik'],
    'items' => [['price' => 5, 'label' => 'a'], ['price' => 7, 'label' => 'b']],
];

class PcgRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string'],
            'email' => ['required', 'email'],
            'title' => ['required', 'array'],
            'title.*' => ['required', 'string'],
            'items' => ['required', 'array'],
            'items.*.price' => ['required', 'numeric'],
            'items.*.label' => ['required', 'string'],
        ];
    }
}

class PcgRefusedRequest extends PcgRequest
{
    public function authorize(): bool
    {
        return false;
    }
}

class PcgController
{
    public function store(PcgRequest $request): JsonResponse
    {
        return pcgWrite();
    }

    public function refused(PcgRefusedRequest $request): JsonResponse
    {
        return pcgWrite();
    }

    public function inline(Request $request): JsonResponse
    {
        pcgWrite();
        $request->validate(['name' => ['required']]);

        return response()->json(['saved' => true]);
    }

    public function unvalidated(): JsonResponse
    {
        return pcgWrite();
    }
}

function pcgWrite(): JsonResponse
{
    DB::table('settings')->insert(['group' => 'precognition', 'key' => (string) Str::uuid(), 'value' => 'x']);

    return response()->json(['saved' => true]);
}

function pcgWrites(): int
{
    return DB::table('settings')->where('group', 'precognition')->count();
}

/**
 * The headers go with this one request only; withHeader() would keep them.
 *
 * @param  array<string, mixed>  $data
 */
function pcgCheck(array $data, ?string $only = null, string $url = PCG_URL): TestResponse
{
    return test()->postJson($url, $data, array_filter([
        'Precognition' => 'true',
        'Precognition-Validate-Only' => $only,
    ], static fn (?string $value): bool => $value !== null));
}

function pcgUser(): AuthUser
{
    $user = new class extends AuthUser
    {
        protected $table = 'users';
    };

    return $user->forceFill(['id' => 1, 'name' => 'Ada', 'email' => 'ada@precognition.test', 'password' => 'x']);
}

beforeEach(function (): void {
    CheckResourcePermission::flushCache();
    // Bootstrap does this in a consumer app; without it Laravel's handler answers.
    ApiExceptionHandler::register(new ExceptionConfiguration(app(ExceptionHandler::class)));
});

dataset('pcg routes', [
    'web group' => [static fn (): RoutingRoute => Route::post(PCG_URL, [PcgController::class, 'store'])->middleware('web')],
    'api group' => [static fn (): RoutingRoute => Route::post(PCG_URL, [PcgController::class, 'store'])->middleware('api')],
    'no group' => [static fn (): RoutingRoute => Route::post(PCG_URL, [PcgController::class, 'store'])],
    'closure' => [static fn (): RoutingRoute => Route::post(PCG_URL, static fn (PcgRequest $request): JsonResponse => pcgWrite())],
    'already precognitive' => [static fn (): RoutingRoute => Route::post(PCG_URL, [PcgController::class, 'store'])->middleware('precognitive')],
]);

it('answers a valid step with 204 and writes nothing', function (Closure $route): void {
    $route();

    // One step of an otherwise empty form.
    pcgCheck(['name' => 'Ada'], 'name')
        ->assertSuccessfulPrecognition()
        ->assertHeader('Precognition', 'true');

    // Data that passes every rule, with and without a list of keys.
    pcgCheck(PCG_VALID, 'name,email')->assertSuccessfulPrecognition()->assertHeader('Precognition', 'true');
    pcgCheck(PCG_VALID)->assertSuccessfulPrecognition()->assertHeader('Precognition', 'true');

    expect(pcgWrites())->toBe(0);
})->with('pcg routes');

it('writes only for the normal requests when one route object serves both kinds', function (Closure $route): void {
    $object = $route();

    $this->postJson(PCG_URL, PCG_VALID)->assertOk();
    expect(pcgWrites())->toBe(1)
        // The list a long-lived worker would reuse.
        ->and($object->computedMiddleware)->not->toBeNull()->not->toContain(HandlePrecognitiveRequests::class);

    pcgCheck(PCG_VALID)->assertSuccessfulPrecognition();
    pcgCheck(PCG_VALID)->assertSuccessfulPrecognition();
    expect(pcgWrites())->toBe(1)
        ->and(array_count_values($object->middleware())[HandlePrecognitiveRequests::class])->toBe(1);

    $this->postJson(PCG_URL, PCG_VALID)->assertOk()->assertHeaderMissing('Precognition');
    expect(pcgWrites())->toBe(2);
})->with('pcg routes');

it('answers an invalid step with 422 and only the errors of the listed keys', function (): void {
    Route::post(PCG_URL, [PcgController::class, 'store'])->middleware('web');

    $response = pcgCheck(['email' => 'not-an-email'], 'name,email')
        ->assertUnprocessable()
        ->assertHeader('Precognition', 'true')
        ->assertHeaderMissing('Precognition-Success')
        // The kit's envelope, so this is the kit's handler.
        ->assertJsonPath('success', false);

    expect(array_keys($response->json('errors')))->toBe(['name', 'email'])
        ->and($response->json('errors.name'))->toBeArray()->each->toBeString()
        ->and(pcgWrites())->toBe(0);
});

it('selects nested rules with a wildcard', function (string $only, array $keys): void {
    Route::post(PCG_URL, [PcgController::class, 'store'])->middleware('web');

    $response = pcgCheck([
        'title' => ['en' => 'Title', 'tr' => ''],
        'items' => [['price' => 5], ['price' => 'x']],
    ], $only)->assertUnprocessable();

    expect(array_keys($response->json('errors')))->toBe($keys)
        ->and(pcgWrites())->toBe(0);
})->with([
    'repeater column' => ['items.*.price', ['items.1.price']],
    'translations' => ['title.*', ['title.tr']],
]);

it('does not run a controller that validates in its body or not at all', function (string $method): void {
    Route::post(PCG_URL, [PcgController::class, $method])->middleware('web');

    // The rules are in the body, so even invalid data is answered with 204.
    pcgCheck([], 'name')->assertSuccessfulPrecognition()->assertHeader('Precognition', 'true');

    expect(pcgWrites())->toBe(0);
})->with(['inline', 'unvalidated']);

it('still refuses a guest', function (): void {
    Route::post(PCG_URL, [PcgController::class, 'store'])->middleware(['web', 'auth']);

    pcgCheck(PCG_VALID)->assertUnauthorized()->assertHeaderMissing('Precognition-Success');

    // The same request passes once signed in, so `auth` was the refusal.
    $this->actingAs(pcgUser());
    pcgCheck(PCG_VALID)->assertSuccessfulPrecognition();
    expect(pcgWrites())->toBe(0);
});

it('still refuses a user without the permission of the route', function (): void {
    Permission::findOrCreate('widgets.create');
    Route::post(PCG_URL, [PcgController::class, 'store'])->middleware(['web', 'check.permission'])->name('widgets.store');
    $this->actingAs(pcgUser());

    pcgCheck(PCG_VALID)->assertForbidden()->assertHeaderMissing('Precognition-Success');

    expect(pcgWrites())->toBe(0);
});

it('still refuses what the form request does not authorize', function (): void {
    Route::post(PCG_URL, [PcgController::class, 'refused'])->middleware('web');

    pcgCheck(PCG_VALID, 'name')->assertForbidden()->assertHeaderMissing('Precognition-Success');

    expect(pcgWrites())->toBe(0);
});

it('still refuses a route that is blocked while impersonating', function (): void {
    // The kernel comes first: it is what gives the router its `web` group.
    app(HttpKernel::class);
    $provider = app()->getProvider(StarterKitServiceProvider::class);
    (new ReflectionMethod($provider, 'attachImpersonationGuardMiddleware'))->invoke($provider, app('router'));

    Route::post(PCG_URL, [PcgController::class, 'store'])->middleware('web')->name('api-tokens.store');

    $this->withSession([ImpersonationSession::IMPERSONATOR_ID => 1]);

    pcgCheck(PCG_VALID, 'name')
        ->assertForbidden()
        ->assertHeaderMissing('Precognition-Success')
        ->assertJsonPath('message', __(PreventDuringImpersonation::MESSAGE_KEY));

    expect(pcgWrites())->toBe(0);
});

it('leaves a request without the header alone', function (): void {
    $route = Route::post(PCG_URL, [PcgController::class, 'store'])->middleware('web');

    $response = $this->postJson(PCG_URL, PCG_VALID)
        ->assertOk()
        ->assertHeaderMissing('Precognition')
        ->assertHeaderMissing('Precognition-Success');

    expect((string) $response->headers->get('Vary'))->not->toContain('Precognition')
        ->and($route->middleware())->toBe(['web'])
        ->and(app('router')->gatherRouteMiddleware($route))->not->toContain(HandlePrecognitiveRequests::class)
        ->and(pcgWrites())->toBe(1);
});

it('retains the computed stack when a reused ordinary route gains no middleware', function (): void {
    $route = Route::post(PCG_URL, [PcgController::class, 'store'])->middleware('web');
    $this->postJson(PCG_URL, PCG_VALID)->assertOk();

    $computed = $route->computedMiddleware;
    expect($computed)->toBe(['web']);

    Route::matched(static function (RouteMatched $event) use ($route, $computed): void {
        if ($event->route === $route) {
            expect($event->route->computedMiddleware)->toBe($computed);
        }
    });

    $this->postJson(PCG_URL, PCG_VALID)->assertOk();
    expect(pcgWrites())->toBe(2);
});

it('runs guards appended by a legacy Fortify provider to a precomputed route', function (): void {
    $route = Route::post(PCG_URL, [PcgController::class, 'store'])->name('register.store');
    expect($route->gatherMiddleware())->toBe([]);

    RateLimiter::for('mail-trigger', static fn () => Limit::none());
    Route::aliasMiddleware('turnstile', PcgLegacyFortifyGuard::class);
    Route::matched(static function (RouteMatched $event): void {
        if ($event->route->getName() === 'register.store') {
            $event->route->middleware(['throttle:5,1', 'throttle:mail-trigger', 'turnstile']);
        }
    });

    $this->postJson(PCG_URL, PCG_VALID)->assertForbidden();
    expect($route->computedMiddleware)->toContain('turnstile')
        ->and(pcgWrites())->toBe(0);
});

class PcgLegacyFortifyGuard
{
    public function handle(): never
    {
        abort(403);
    }
}
