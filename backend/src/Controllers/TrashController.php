<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\Trash;

/** Menu Sampah: lihat, pulihkan, hapus permanen. */
final class TrashController
{
    /** GET /api/trash */
    public function index(Request $request): void
    {
        $user = Auth::require();
        Response::json(['data' => Trash::list($user), 'retention_days' => Trash::retentionDays()]);
    }

    /** POST /api/trash/restore {type, id} */
    public function restore(Request $request): void
    {
        $user = Auth::require();
        Trash::restore($user, $request->string('type'), (int) $request->input('id', 0));
        Response::json(['message' => 'Item dipulihkan.']);
    }

    /** POST /api/trash/purge {type, id} */
    public function purge(Request $request): void
    {
        $user = Auth::require();
        Trash::purge($user, $request->string('type'), (int) $request->input('id', 0));
        Response::json(['message' => 'Item dihapus permanen.']);
    }

    /** POST /api/trash/empty */
    public function empty(Request $request): void
    {
        $user = Auth::require();
        Response::json(['purged' => Trash::purgeAll($user)]);
    }
}
