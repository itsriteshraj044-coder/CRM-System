<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Tenant;
use App\Services\Comm\Mailer;

/** In-app notifications (bell) with optional email copy based on user preferences. */
final class Notifier
{
    public static function notify(int $userId, string $type, string $title, string $body = '', ?string $url = null, bool $email = true): ?int
    {
        $user = DB::first('SELECT id, organization_id, email, name, preferences, status FROM users WHERE id = ? AND organization_id = ? AND deleted_at IS NULL', [$userId, Tenant::id()]);
        if (!$user || $user['status'] !== 'active') {
            return null;
        }
        $id = DB::insert('notifications', [
            'organization_id' => Tenant::id(), 'user_id' => $userId, 'type' => $type,
            'title' => mb_substr($title, 0, 255), 'body' => mb_substr($body, 0, 1000), 'url' => $url, 'created_at' => DB::now(),
        ]);
        $prefs = $user['preferences'] ? (json_decode($user['preferences'], true) ?: []) : [];
        $emailOn = $prefs['email_notifications'] ?? true;
        if ($email && $emailOn && Mailer::config(Tenant::id()) !== null) {
            $link = $url ? '<p><a href="' . e(url($url)) . '" style="display:inline-block;padding:10px 18px;background:#151618;color:#fff;border-radius:999px;text-decoration:none">Open in CRM</a></p>' : '';
            $res = Mailer::send($user['email'], $title, '<p>Hi ' . e($user['name']) . ',</p><p>' . nl2br(e($body)) . '</p>' . $link, ['user_id' => $userId]);
            if ($res['ok']) {
                DB::update('notifications', ['emailed_at' => DB::now()], ['id' => $id]);
            }
        }
        return $id;
    }

    /** Notify every active user that holds a given role slug. */
    public static function notifyRole(string $roleSlug, string $type, string $title, string $body = '', ?string $url = null): int
    {
        $ids = DB::column(
            "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE u.organization_id = ? AND r.slug = ? AND u.status = 'active' AND u.deleted_at IS NULL",
            [Tenant::id(), $roleSlug]
        );
        foreach ($ids as $id) {
            self::notify((int) $id, $type, $title, $body, $url);
        }
        return count($ids);
    }

    /** Notify organization admins. */
    public static function notifyAdmins(string $type, string $title, string $body = '', ?string $url = null): void
    {
        $ids = DB::column(
            "SELECT u.id FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.organization_id = ? AND (u.is_owner = 1 OR r.is_admin = 1) AND u.status = 'active' AND u.deleted_at IS NULL",
            [Tenant::id()]
        );
        foreach ($ids as $id) {
            self::notify((int) $id, $type, $title, $body, $url);
        }
    }
}
