<?php

namespace Lvntr\StarterKit\Http\Controllers;

use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Lvntr\StarterKit\Domain\DatatableView\Models\DatatableView;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Facades\DatatableViews;
use Lvntr\StarterKit\Http\Responses\ApiResponse;

/**
 * Saved views of a registered table: a user's own and the ones shared with the team.
 *
 * Every endpoint resolves the key and checks the table's permission before it
 * reads any other input, and answers with the whole list. A view the caller
 * cannot see is a 404 everywhere, so its existence does not leak.
 */
class DatatableViewController extends Controller
{
    private const SHARE_PERMISSION = 'saved-views.share';

    private const MAX_VIEWS = 50;

    private const MAX_PAYLOAD_KILOBYTES = 16;

    private const TABLE_DEFAULTS = 'sk_datatable_view_defaults';

    public function list(Request $request, string $key): ApiResponse|JsonResponse
    {
        $this->authorizeTable($key);

        return $this->views($request, $key);
    }

    public function save(Request $request, string $key): ApiResponse|JsonResponse
    {
        $this->authorizeTable($key);

        $input = $request->validate($this->saveRules());
        $payload = $this->payload($request->input('view'));
        $name = trim($input['name']);
        $userId = $this->userId($request);

        $this->write($request, function () use ($key, $name, $payload, $userId): void {
            $own = DatatableView::query()->where('user_id', $userId)->where('table_key', $key);
            $view = (clone $own)->where('name_hash', DatatableView::hashName($name))->first();

            if ($view === null) {
                if ($own->count() >= self::MAX_VIEWS) {
                    throw ApiException::unprocessable(__('sk-datatable.view_limit', ['max' => self::MAX_VIEWS]));
                }

                $view = new DatatableView([
                    'user_id' => $userId,
                    'table_key' => $key,
                    'name_hash' => DatatableView::hashName($name),
                ]);
            } elseif ($view->is_shared) {
                // The new content reaches the team as well.
                $this->authorizeSharing();
            }

            $view->fill(['name' => $name, 'payload' => $payload])->save();
        });

        return $this->views($request, $key);
    }

    public function setDefault(Request $request, string $key): ApiResponse|JsonResponse
    {
        $this->authorizeTable($key);

        $viewId = $request->validate(['view_id' => ['present', 'nullable', 'integer']])['view_id'];
        $userId = $this->userId($request);

        $this->write($request, function () use ($request, $key, $viewId, $userId): void {
            $row = ['user_id' => $userId, 'table_key' => $key];

            if ($viewId === null) {
                DB::table(self::TABLE_DEFAULTS)->where($row)->delete();

                return;
            }

            DB::table(self::TABLE_DEFAULTS)->upsert(
                [...$row, 'view_id' => $this->lockedView($request, $key, $viewId)->id],
                ['user_id', 'table_key'],
                ['view_id'],
            );
        });

        return $this->views($request, $key);
    }

    public function share(Request $request, string $key, string $view): ApiResponse|JsonResponse
    {
        $this->authorizeTable($key);

        $request->validate(['is_shared' => ['required', 'boolean']]);
        $shared = $request->boolean('is_shared');
        $userId = $this->userId($request);

        $this->write($request, function () use ($request, $key, $view, $shared, $userId): void {
            $model = $this->lockedView($request, $key, $view);

            if (! $model->isOwnedBy($userId)) {
                throw ApiException::forbidden();
            }

            if ($shared) {
                $this->authorizeSharing();
            }

            $model->update(['is_shared' => $shared]);

            if (! $shared) {
                DB::table(self::TABLE_DEFAULTS)->where('view_id', $model->id)->where('user_id', '!=', $userId)->delete();
            }
        });

        return $this->views($request, $key);
    }

    public function remove(Request $request, string $key, string $view): ApiResponse|JsonResponse
    {
        $this->authorizeTable($key);

        $this->write($request, function () use ($request, $key, $view): void {
            $model = $this->lockedView($request, $key, $view);

            if (! $this->canDelete($request, $model)) {
                throw ApiException::forbidden();
            }

            // Its defaults go with it: the foreign key cascades.
            $model->delete();
        });

        return $this->views($request, $key);
    }

    private function authorizeTable(string $key): void
    {
        $table = DatatableViews::get($key) ?? throw ApiException::notFound();

        if (Gate::denies($table['permission'])) {
            throw ApiException::forbidden();
        }
    }

    private function authorizeSharing(): void
    {
        if (! $this->canShare()) {
            throw ApiException::forbidden();
        }
    }

    /**
     * What the team sees must not change through an impersonated account: it would
     * stay after `leave`. PreventDuringImpersonation closes the share route itself.
     */
    private function canShare(): bool
    {
        return ! ImpersonationSession::isActive() && Gate::allows(self::SHARE_PERMISSION);
    }

    private function canDelete(Request $request, DatatableView $view): bool
    {
        if ($view->is_shared && ImpersonationSession::isActive()) {
            return false;
        }

        $user = $request->user();

        return $view->isOwnedBy($this->userId($request))
            || ($view->is_shared && $user instanceof User && $user->hasRole('system_admin'));
    }

    private function userId(Request $request): string
    {
        return (string) $request->user()->getAuthIdentifier();
    }

    /**
     * Run a write while holding the caller's own user row.
     *
     * One user's writes thus run one after another, so neither the unique keys
     * nor the cap can be raced. The view rows would not do: with none stored yet
     * there is nothing to lock. Always taken first, so two writes cannot
     * deadlock over the order; the retries cover what other code may hold.
     */
    private function write(Request $request, Closure $callback): void
    {
        $user = $request->user();

        DB::transaction(function () use ($user, $callback): void {
            $user->newQueryWithoutScopes()->whereKey($user->getKey())->lockForUpdate()->value($user->getKeyName());

            $callback();
        }, 3);
    }

    /**
     * Locked, so a view cannot become a default while its owner stops sharing it.
     */
    private function lockedView(Request $request, string $key, int|string $id): DatatableView
    {
        return DatatableView::query()
            ->visibleTo($this->userId($request), $key)
            ->whereKey((int) $id)
            ->lockForUpdate()
            ->first() ?? throw ApiException::notFound();
    }

    private function views(Request $request, string $key): ApiResponse|JsonResponse
    {
        $userId = $this->userId($request);

        // Sorted here: databases disagree on case and on accented letters.
        $views = DatatableView::query()
            ->visibleTo($userId, $key)
            ->get()
            ->sort(fn (DatatableView $a, DatatableView $b): int => strcmp(mb_strtolower($a->name), mb_strtolower($b->name)) ?: $a->id <=> $b->id)
            ->values();

        $defaultId = DB::table(self::TABLE_DEFAULTS)->where('user_id', $userId)->where('table_key', $key)->value('view_id');

        return to_api([
            'can_share' => $this->canShare(),
            'default_id' => $views->firstWhere('id', $defaultId)?->id,
            'views' => $views->map(fn (DatatableView $view): array => [
                'id' => $view->id,
                'name' => $view->name,
                'is_shared' => $view->is_shared,
                'is_own' => $view->isOwnedBy($userId),
                'can_delete' => $this->canDelete($request, $view),
                // An empty PHP array would reach the client as a list.
                'view' => [...$view->payload, 'filters' => (object) $view->payload['filters']],
            ])->all(),
        ]);
    }

    /**
     * Shape and size only: the table drops what it does not know.
     *
     * The lists are checked in closures, not with `*` rules: filter keys may hold
     * dots, and `*` would expand to one rule per entry before any `max` applies.
     *
     * @return array<string, list<mixed>>
     */
    private function saveRules(): array
    {
        $isText = static fn (mixed $value, int $max): bool => is_string($value) && mb_strlen($value) <= $max;

        $columns = ['bail', 'present', 'array', 'list', 'max:200', static function (string $attribute, array $value, Closure $fail) use ($isText): void {
            if (! array_all($value, static fn (mixed $column): bool => $isText($column, 100))) {
                $fail('validation.in')->translate();
            }
        }];

        $filterValue = static fn (mixed $value): bool => match (true) {
            is_array($value) => array_is_list($value)
                && count($value) <= 2
                && array_all($value, static fn (mixed $entry): bool => $entry === null || $isText($entry, 255)),
            is_string($value) => $isText($value, 255),
            default => $value === null || is_scalar($value),
        };

        return [
            'name' => ['bail', 'required', 'string', 'max:60', static function (string $attribute, string $value, Closure $fail): void {
                // Stored, it would break the JSON answer of everyone who sees the view.
                if (! mb_check_encoding($value, 'UTF-8')) {
                    $fail('validation.string')->translate();
                }
            }],
            'view' => ['required', 'array'],
            'view.search' => ['nullable', 'string', 'max:255'],
            'view.sortKey' => ['nullable', 'string', 'max:100'],
            'view.sortOrder' => ['bail', 'required', 'string', 'in:asc,desc'],
            'view.perPage' => ['bail', 'required', 'integer', 'between:1,500'],
            'view.filters' => ['bail', 'present', 'array', 'max:50', static function (string $attribute, array $value, Closure $fail) use ($filterValue): void {
                if (! array_all($value, $filterValue)) {
                    $fail('validation.in')->translate();
                }
            }],
            'view.order' => $columns,
            'view.hidden' => $columns,
        ];
    }

    /**
     * The validated view reduced to the keys that are stored.
     *
     * @param  array<string, mixed>  $view
     * @return array<string, mixed>
     */
    private function payload(array $view): array
    {
        $payload = [
            'search' => $view['search'] ?? null,
            'sortKey' => $view['sortKey'] ?? null,
            'sortOrder' => $view['sortOrder'],
            'perPage' => (int) $view['perPage'],
            'filters' => $view['filters'],
            'order' => $view['order'],
            'hidden' => $view['hidden'],
        ];

        // Encoded the way the browser does it, so a non-ASCII letter counts once.
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // False for text that is not UTF-8, which only a form post can carry.
        if ($json === false || strlen($json) > self::MAX_PAYLOAD_KILOBYTES * 1024) {
            throw ValidationException::withMessages([
                'view' => __('validation.max.file', ['attribute' => 'view', 'max' => self::MAX_PAYLOAD_KILOBYTES]),
            ]);
        }

        return $payload;
    }
}
