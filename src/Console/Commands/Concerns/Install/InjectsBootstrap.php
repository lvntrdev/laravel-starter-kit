<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Install;

use Lvntr\StarterKit\Console\Commands\InstallCommand;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * Format-preserving edits of bootstrap/app.php and bootstrap/providers.php.
 *
 * Part of {@see InstallCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait InjectsBootstrap
{
    /**
     * Wire the starter kit into bootstrap/app.php without overwriting the
     * Laravel defaults. Adds:
     *   - `api: __DIR__ . '/../routes/api.php'` to `withRouting()`
     *   - `\Lvntr\StarterKit\Bootstrap::middleware($middleware);` call inside
     *     the `withMiddleware()` closure
     *   - `\Lvntr\StarterKit\Bootstrap::exceptions($exceptions);` call inside
     *     the `withExceptions()` closure
     */
    private function injectBootstrapApp(): void
    {
        $path = base_path('bootstrap/app.php');

        if (! $this->files->exists($path)) {
            return;
        }

        // Idempotent — the helper reference is the strongest marker.
        if (str_contains($this->files->get($path), 'Lvntr\\StarterKit\\Bootstrap')) {
            return;
        }

        $injected = $this->modifyPhpFileAst($path, function (array $stmts): bool {
            $return = null;
            foreach ($stmts as $stmt) {
                if ($stmt instanceof Stmt\Return_) {
                    $return = $stmt;
                    break;
                }
            }

            if ($return === null || ! $return->expr instanceof Node\Expr\MethodCall) {
                return false;
            }

            $changed = false;

            $this->walkMethodChain($return->expr, function (Node\Expr\MethodCall $call) use (&$changed): void {
                if (! $call->name instanceof Node\Identifier) {
                    return;
                }

                match ($call->name->name) {
                    'withRouting' => $this->addApiRouteArg($call, $changed),
                    'withMiddleware' => $this->addBootstrapCall($call, 'middleware', '$middleware', $changed),
                    'withExceptions' => $this->addBootstrapCall($call, 'exceptions', '$exceptions', $changed),
                    default => null,
                };
            });

            return $changed;
        });

        // A false return here (the idempotency guard above already ruled out the
        // "already wired" case) means the AST edit could not find the expected
        // application-builder chain. Don't fail silently — tell the operator the
        // exact lines to add so bootstrap wiring is never quietly missing.
        if (! $injected) {
            $this->warnBootstrapManualWiring();
        }
    }

    /**
     * Emit the manual bootstrap/app.php wiring instructions when the automatic
     * AST injection could not be applied.
     */
    private function warnBootstrapManualWiring(): void
    {
        $this->newLine();
        $this->components->warn('Could not automatically wire bootstrap/app.php — add these manually:');
        $this->line("  <fg=cyan>->withRouting(api: __DIR__.'/../routes/api.php', /* keep existing args */)</>");
        $this->line('  <fg=cyan>->withMiddleware(function ($middleware) { \\Lvntr\\StarterKit\\Bootstrap::middleware($middleware); })</>');
        $this->line('  <fg=cyan>->withExceptions(function ($exceptions) { \\Lvntr\\StarterKit\\Bootstrap::exceptions($exceptions); })</>');
        $this->newLine();
    }

    /**
     * Register starter kit providers in bootstrap/providers.php without
     * dropping the user's existing entries.
     */
    private function injectBootstrapProviders(): void
    {
        $path = base_path('bootstrap/providers.php');

        if (! $this->files->exists($path)) {
            return;
        }

        $providers = [
            'App\\Providers\\DomainServiceProvider',
            'App\\Providers\\FortifyServiceProvider',
            'App\\Providers\\SettingsServiceProvider',
        ];

        $this->modifyPhpFileAst($path, function (array $stmts) use ($providers): bool {
            // The shipped stub lists these providers by their short name via
            // `use` imports (e.g. `DomainServiceProvider::class`). Resolving the
            // use-alias map lets us compare against the canonical FQCN so we do
            // not append a fully-qualified duplicate of an already-listed
            // provider — a duplicate would boot the provider twice and register
            // its event listeners twice.
            $useMap = $this->collectUseAliases($stmts);

            $return = null;
            foreach ($stmts as $stmt) {
                if ($stmt instanceof Stmt\Return_) {
                    $return = $stmt;
                    break;
                }
            }

            if ($return === null || ! $return->expr instanceof Node\Expr\Array_) {
                return false;
            }

            $array = $return->expr;
            $existing = $this->collectProviderClassNames($array, $useMap);
            $changed = false;

            foreach ($providers as $fqcn) {
                if (in_array($fqcn, $existing, true)) {
                    continue;
                }

                $array->items[] = new Node\ArrayItem(
                    new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($fqcn), 'class'),
                );
                $changed = true;
            }

            return $changed;
        });
    }

    /**
     * Walk a left-associative method chain (`foo()->bar()->baz()`) from the
     * outermost call inward, invoking the callback on each MethodCall node.
     */
    private function walkMethodChain(Node\Expr\MethodCall $call, callable $callback): void
    {
        $callback($call);

        if ($call->var instanceof Node\Expr\MethodCall) {
            $this->walkMethodChain($call->var, $callback);
        }
    }

    /**
     * Add `api: __DIR__ . '/../routes/api.php'` to a `withRouting()` call if
     * no `api` named argument exists yet.
     */
    private function addApiRouteArg(Node\Expr\MethodCall $call, bool &$changed): void
    {
        foreach ($call->args as $arg) {
            if ($arg instanceof Node\Arg && $arg->name instanceof Node\Identifier && $arg->name->name === 'api') {
                return;
            }
        }

        $apiValue = new Node\Expr\BinaryOp\Concat(
            new Node\Scalar\MagicConst\Dir,
            new Node\Scalar\String_('/../routes/api.php'),
        );

        $newArg = new Node\Arg($apiValue, name: new Node\Identifier('api'));

        // Keep ordering stable: append after the existing `web:` arg when present,
        // otherwise insert at the front of the argument list.
        $insertAt = count($call->args);
        foreach ($call->args as $index => $arg) {
            if ($arg instanceof Node\Arg && $arg->name instanceof Node\Identifier && $arg->name->name === 'web') {
                $insertAt = $index + 1;
                break;
            }
        }

        array_splice($call->args, $insertAt, 0, [$newArg]);
        $changed = true;
    }

    /**
     * Append `\Lvntr\StarterKit\Bootstrap::{$method}(${$paramName})` as the
     * first statement of the closure passed to `withMiddleware()` / `withExceptions()`.
     */
    private function addBootstrapCall(Node\Expr\MethodCall $call, string $method, string $paramName, bool &$changed): void
    {
        $closure = $call->args[0] ?? null;

        if (! $closure instanceof Node\Arg || ! $closure->value instanceof Node\Expr\Closure) {
            return;
        }

        $paramIdent = ltrim($paramName, '$');

        $bootstrapCall = new Stmt\Expression(
            new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('Lvntr\\StarterKit\\Bootstrap'),
                $method,
                [new Node\Arg(new Node\Expr\Variable($paramIdent))],
            ),
        );

        // Prepend to preserve any user-added statements below it.
        array_unshift($closure->value->stmts, $bootstrapCall);
        $changed = true;
    }

    /**
     * Collect all class names currently listed in a providers array, resolved to
     * their canonical fully-qualified form so a `Foo::class` written against a
     * `use App\Providers\Foo;` import compares equal to `App\Providers\Foo`.
     *
     * @param  array<string, string>  $useMap  alias => FQCN from the file's `use` statements
     * @return list<string>
     */
    private function collectProviderClassNames(Node\Expr\Array_ $array, array $useMap = []): array
    {
        $names = [];

        foreach ($array->items as $item) {
            if (! $item instanceof Node\ArrayItem) {
                continue;
            }

            if ($item->value instanceof Node\Expr\ClassConstFetch
                && $item->value->class instanceof Node\Name
            ) {
                $names[] = $this->resolveClassName($item->value->class, $useMap);
            }
        }

        return $names;
    }

    /**
     * Build an alias => FQCN map from the file's top-level `use` statements
     * (class imports only) so short class references can be resolved.
     *
     * @param  array<Stmt>  $stmts
     * @return array<string, string>
     */
    private function collectUseAliases(array $stmts): array
    {
        $map = [];

        foreach ($stmts as $stmt) {
            if (! $stmt instanceof Stmt\Use_ || $stmt->type !== Stmt\Use_::TYPE_NORMAL) {
                continue;
            }

            foreach ($stmt->uses as $use) {
                $fqcn = $use->name->toString();
                $alias = $use->alias?->toString() ?? $use->name->getLast();
                $map[$alias] = $fqcn;
            }
        }

        return $map;
    }

    /**
     * Resolve a class-reference name to its canonical FQCN (no leading slash).
     *
     * Fully-qualified names are returned as-is; an unqualified name whose first
     * segment matches a `use` alias is expanded against that import; otherwise
     * the name is returned verbatim.
     *
     * @param  array<string, string>  $useMap
     */
    private function resolveClassName(Node\Name $name, array $useMap): string
    {
        if ($name instanceof Node\Name\FullyQualified) {
            return $name->toString();
        }

        $first = $name->getFirst();

        if (isset($useMap[$first])) {
            $rest = array_slice($name->getParts(), 1);

            return $rest === [] ? $useMap[$first] : $useMap[$first].'\\'.implode('\\', $rest);
        }

        return $name->toString();
    }
}
