<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Models\Notification;

/** In-app notification centre (bell dropdown feed + full list). */
final class NotificationController extends Controller
{
    public function index(Request $request): Response
    {
        $q = Notification::query()->where('user_id', Auth::id())->orderBy('id', 'DESC');
        $filter = $request->str('filter', 'all');
        if ($filter === 'unread') {
            $q->whereNull('read_at');
        }
        return $this->view('org/notifications/index', ['title' => 'Notifications', 'p' => $q->paginate($request->int('page', 1), 25), 'filter' => $filter]);
    }

    public function feed(Request $request): Response
    {
        $items = DB::select('SELECT id, type, title, body, url, read_at, created_at FROM notifications WHERE organization_id = ? AND user_id = ? ORDER BY id DESC LIMIT 15', [Tenant::id(), Auth::id()]);
        $unread = (int) DB::value('SELECT COUNT(*) FROM notifications WHERE organization_id = ? AND user_id = ? AND read_at IS NULL', [Tenant::id(), Auth::id()]);
        return $this->json([
            'unread' => $unread,
            'items' => array_map(fn ($n) => ['id' => (int) $n['id'], 'title' => $n['title'], 'body' => $n['body'], 'read_at' => $n['read_at'], 'type' => $n['type'], 'ago' => time_ago($n['created_at'])], $items),
        ]);
    }

    public function open(Request $request, int $id): Response
    {
        $n = Notification::firstWhere(['id' => $id, 'user_id' => Auth::id()]);
        if (!$n) {
            return Response::redirect('/notifications');
        }
        if (!$n['read_at']) {
            DB::update('notifications', ['read_at' => DB::now()], ['id' => $id, 'user_id' => Auth::id()]);
        }
        $to = (string) $n['url'];
        return Response::redirect(str_starts_with($to, '/') && !str_starts_with($to, '//') ? $to : '/notifications');
    }

    public function readAll(Request $request): Response
    {
        DB::query('UPDATE notifications SET read_at = ? WHERE organization_id = ? AND user_id = ? AND read_at IS NULL', [DB::now(), Tenant::id(), Auth::id()]);
        return $this->done($request, 'All notifications marked as read.', '/notifications');
    }
}
