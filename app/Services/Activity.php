<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Tenant;

/** Record timeline activity (calls, emails, WhatsApp, status changes, notes...) for a CRM record. */
final class Activity
{
    public const TYPES = [
        'created' => ['Created', 'plus-circle', '#3b82f6'],
        'note' => ['Note', 'sticky-note', '#f59e0b'],
        'call' => ['Call', 'phone', '#10b981'],
        'email' => ['Email', 'mail', '#6366f1'],
        'whatsapp' => ['WhatsApp', 'message-circle', '#22c55e'],
        'sms' => ['SMS', 'smartphone', '#0ea5e9'],
        'meeting' => ['Meeting', 'users', '#8b5cf6'],
        'status_change' => ['Status changed', 'refresh-cw', '#a855f7'],
        'stage_change' => ['Stage changed', 'git-branch', '#a855f7'],
        'assignment' => ['Assigned', 'user-check', '#06b6d4'],
        'converted' => ['Converted', 'badge-check', '#10b981'],
        'task' => ['Task', 'check-square', '#64748b'],
        'attachment' => ['File', 'paperclip', '#64748b'],
        'meta' => ['Meta Lead Ad', 'facebook', '#1877f2'],
        'automation' => ['Automation', 'zap', '#f97316'],
        'updated' => ['Updated', 'pencil', '#64748b'],
        'privacy' => ['Privacy', 'shield', '#ef4444'],
    ];

    public static function log(string $subjectType, int $subjectId, string $type, string $title, ?string $body = null, array $meta = [], ?int $userId = null): int
    {
        return DB::insert('activities', [
            'organization_id' => Tenant::id(),
            'user_id' => $userId ?? Auth::id(),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'type' => $type,
            'title' => mb_substr($title, 0, 255),
            'body' => $body,
            'meta' => $meta ?: null,
            'created_at' => DB::now(),
        ]);
    }

    public static function timeline(string $subjectType, int $subjectId, int $limit = 100): array
    {
        return DB::select(
            'SELECT a.*, u.name AS user_name FROM activities a LEFT JOIN users u ON u.id = a.user_id
             WHERE a.organization_id = ? AND a.subject_type = ? AND a.subject_id = ? ORDER BY a.created_at DESC, a.id DESC LIMIT ' . (int) $limit,
            [Tenant::id(), $subjectType, $subjectId]
        );
    }
}
