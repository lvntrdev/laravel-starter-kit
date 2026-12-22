<?php

namespace Lvntr\StarterKit\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Routing\Controller;
use Lvntr\StarterKit\Domain\Notification\NotificationPreferences;
use Lvntr\StarterKit\Http\Responses\ApiResponse;

/**
 * Database notifications of the signed-in user (topbar bell + panel).
 *
 * Authorization is ownership, not a permission: every query goes through
 * $request->user()->notifications(), so another user's id is simply not
 * found (404) — there is no global DatabaseNotification lookup here.
 *
 * Response shapes (inside the ApiResponse `data` envelope):
 *   index        { items: [{ id, type, data, read_at, created_at }], unread_count,
 *                  pagination: { current_page, last_page, per_page, total } }
 *   unreadCount  { unread_count }
 *   markRead     { unread_count }
 *   markAllRead  { unread_count }
 *   preferences  [{ key, label, description, channels: { database?, mail? } }]
 *
 * `data` is whatever the notification's toArray()/toDatabase() returned; the
 * bell reads { title, body?, url?, icon?, severity? }.
 */
class NotificationController extends Controller
{
    private const MAX_PER_PAGE = 50;

    public function index(Request $request): ApiResponse
    {
        $user = $this->user($request);
        $perPage = min(self::MAX_PER_PAGE, max(1, $request->integer('per_page', 15)));

        $page = $user->notifications()->latest()->orderByDesc('id')->paginate($perPage); // id: stable order for same-second rows

        return ApiResponse::success([
            'items' => array_map(fn (DatabaseNotification $n): array => [
                'id' => $n->getKey(),
                'type' => $n->getAttribute('type'),
                'data' => $n->getAttribute('data'),
                'read_at' => to_api_date($n->getAttribute('read_at')),
                'created_at' => to_api_date($n->getAttribute('created_at')),
            ], $page->items()),
            'unread_count' => $user->unreadNotifications()->count(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function unreadCount(Request $request): ApiResponse
    {
        return ApiResponse::success(['unread_count' => $this->user($request)->unreadNotifications()->count()]);
    }

    public function markRead(Request $request, string $id): ApiResponse
    {
        $user = $this->user($request);

        $user->notifications()->whereKey($id)->firstOrFail()->markAsRead();

        return ApiResponse::success(['unread_count' => $user->unreadNotifications()->count()]);
    }

    public function markAllRead(Request $request): ApiResponse
    {
        $user = $this->user($request);

        $user->unreadNotifications()->update(['read_at' => now()]);

        return ApiResponse::success(['unread_count' => 0]);
    }

    public function preferences(Request $request, NotificationPreferences $preferences): ApiResponse
    {
        return ApiResponse::success($preferences->for($this->user($request)));
    }

    public function savePreferences(Request $request, NotificationPreferences $preferences): ApiResponse
    {
        $choices = $request->validate([
            'preferences' => ['required', 'array'],
            'preferences.*' => ['array'],
            'preferences.*.*' => ['boolean'],
        ])['preferences'];

        $user = $this->user($request);
        $preferences->save($user, $choices);

        return ApiResponse::success($preferences->for($user), __('sk-message.saved'));
    }

    /**
     * The route tier guarantees an authenticated user; the kit user model is
     * Notifiable. No native return type: the auth provider model is the
     * app's choice, App\Models\User is only its default.
     *
     * @return User
     */
    private function user(Request $request)
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
