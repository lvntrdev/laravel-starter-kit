<?php

namespace Lvntr\StarterKit\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Validation\ValidationException;
use Lvntr\StarterKit\Rules\TurnstileRule;
use Symfony\Component\HttpFoundation\Response;

class ValidateTurnstile
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('services.turnstile.enabled')) {
            return $next($request);
        }

        // CAPTCHA is a browser-form control; API clients have no widget to
        // solve and rely on the route throttles instead. This also keeps an
        // older consumer copy of routes/api/public-api.php, which still lists
        // `turnstile`, from locking the API out once CAPTCHA is turned on.
        if ($this->isApiRoute($request)) {
            return $next($request);
        }

        $errors = [];
        (new TurnstileRule)->validate(
            'cf_turnstile_response',
            $request->input('cf_turnstile_response'),
            function (string $message) use (&$errors): void {
                $errors[] = $message;
            },
        );

        if ($errors !== []) {
            throw ValidationException::withMessages(['cf_turnstile_response' => $errors]);
        }

        return $next($request);
    }

    /**
     * Whether the MATCHED route runs the `api` middleware group — the group
     * `withRouting(api: ...)` wraps every API route file in.
     *
     * Decided from the server-side route definition only. Nothing the client
     * controls (Accept / X-Requested-With headers, expectsJson(), a query or
     * body flag, the URL path) can move a request onto this branch: a client
     * reaches an `api`-group route only by calling an endpoint the operator
     * registered as API. Fails closed — verification stays on when no route
     * is matched, when the route also carries the session-backed `web` group
     * (that is a browser form), or when `api` is explicitly excluded from it.
     * Routes registered under a custom group instead of `api` stay gated.
     */
    private function isApiRoute(Request $request): bool
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return false;
        }

        // gatherMiddleware() returns the names as declared (`api`, `web`,
        // aliases), not the resolved class list a group expands to.
        $middleware = $route->gatherMiddleware();

        if (! in_array('api', $middleware, true)
            || in_array('web', $middleware, true)
            || in_array('api', $route->excludedMiddleware(), true)) {
            return false;
        }

        // Declared names do not reveal a custom group that nests `web` (e.g.
        // 'spa' => ['web', ...]). Resolve the stack the Router will actually
        // run: anything session-backed is a browser form and stays gated.
        $resolved = app(Router::class)->gatherRouteMiddleware($route);

        return ! in_array(StartSession::class, $resolved, true);
    }
}
