<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\Notifications;

final class NotificationController
{
    /** GET /api/notifications?filter=unread&page=&per_page= */
    public function index(Request $request): void
    {
        $user = Auth::require();
        Session::release();
        $page = max(1, (int) $request->query('page', '1'));
        $perPage = min(50, max(5, (int) $request->query('per_page', '20')));
        $result = Notifications::list($user['id'], $request->query('filter') === 'unread', $page, $perPage);
        Response::json($result + [
            'unread' => Notifications::unreadCount($user['id']),
            'page' => $page,
            'per_page' => $perPage,
        ]);
    }

    /** GET /api/notifications/unread-count — dipanggil berkala oleh lonceng */
    public function unreadCount(Request $request): void
    {
        $user = Auth::require();
        Session::release();
        Response::json([
            'unread' => Notifications::unreadCount($user['id']),
            'requests_open' => RequestController::incomingOpenCount($user),
        ]);
    }

    /** POST /api/notifications/read {ids: [..]} atau {all: true} */
    public function markRead(Request $request): void
    {
        $user = Auth::require();
        $all = filter_var($request->input('all', false), FILTER_VALIDATE_BOOLEAN);
        $ids = $request->input('ids', []);
        Notifications::markRead($user['id'], $all ? null : (is_array($ids) ? $ids : []));
        Response::json([
            'unread' => Notifications::unreadCount($user['id']),
            'requests_open' => RequestController::incomingOpenCount($user),
        ]);
    }

    /** DELETE /api/notifications/{id} */
    public function destroy(Request $request): void
    {
        $user = Auth::require();
        Notifications::delete($user['id'], $request->param('id'));
        Response::json([
            'unread' => Notifications::unreadCount($user['id']),
            'requests_open' => RequestController::incomingOpenCount($user),
        ]);
    }

    /** POST /api/notifications/clear-read — hapus semua yang sudah dibaca */
    public function clearRead(Request $request): void
    {
        $user = Auth::require();
        Notifications::delete($user['id'], null);
        Response::json([
            'unread' => Notifications::unreadCount($user['id']),
            'requests_open' => RequestController::incomingOpenCount($user),
        ]);
    }
}
