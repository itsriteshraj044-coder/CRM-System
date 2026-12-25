<?php
declare(strict_types=1);

namespace App\Services\Automation;

use App\Core\DB;
use App\Core\Http;
use App\Core\Tenant;
use App\Services\Activity;
use App\Services\AssignmentEngine;
use App\Services\Comm\Channels;
use App\Services\Comm\Mailer;
use App\Services\LeadService;
use App\Services\Notifier;

/** Workflow action executors. Each returns a human-readable result or throws on failure. */
final class Actions
{
    public static function run(array $a, string $type, int $id, array $ctx): string
    {
        $subject = Context::load($type, $id) ?? throw new \RuntimeException("$type #$id no longer exists");
        $r = fn (string $k, string $default = '', bool $html = false) => Context::render((string) ($a[$k] ?? $default), $type, $subject, $html);
        $url = '/' . ($type === 'task' ? 'tasks' : $type . 's') . '/' . $id;

        switch ($a['type'] ?? '') {
            case 'assign_lead':
                self::requireType($type, 'lead');
                if ($subject['owner_id'] && ($a['method'] ?? 'rules') === 'rules') {
                    return 'Already assigned to ' . $subject['owner_name'];
                }
                $userId = ($a['method'] ?? 'rules') === 'user' ? (int) ($a['user_id'] ?? 0) : (AssignmentEngine::resolve($subject)['user_id'] ?? 0);
                if (!$userId || !AssignmentEngine::activeUsers([$userId])) {
                    return 'No matching assignee (left unassigned)';
                }
                LeadService::update($id, ['owner_id' => $userId], false);
                return 'Assigned to ' . LeadService::userName($userId);

            case 'notify_owner':
                $owner = (int) ($subject['owner_id'] ?? 0);
                if (!$owner) {
                    return 'Skipped: record has no owner';
                }
                Notifier::notify($owner, 'automation', $r('title', 'Automation alert') ?: 'Automation alert', $r('body'), $url);
                return 'Notified ' . ($subject['owner_name'] ?? 'owner');

            case 'notify_user':
                $uid = (int) ($a['user_id'] ?? 0);
                Notifier::notify($uid, 'automation', $r('title', 'Automation alert') ?: 'Automation alert', $r('body'), $url) ?? throw new \RuntimeException('User not found or inactive');
                return 'Notified user #' . $uid;

            case 'notify_role':
                $n = Notifier::notifyRole((string) ($a['role'] ?? ''), 'automation', $r('title', 'Automation alert') ?: 'Automation alert', $r('body'), $url);
                return "Notified $n user(s) with role " . ($a['role'] ?? '');

            case 'send_email':
                $to = match ($a['to'] ?? 'record') {
                    'owner' => $subject['owner_email'] ?? null,
                    'custom' => trim((string) ($a['email'] ?? '')),
                    default => $subject['email'] ?? null,
                };
                if (!$to) {
                    throw new \RuntimeException('No recipient email address');
                }
                $body = nl2br($r('body', '', true));
                $res = Mailer::send($to, $r('subject', 'Hello') ?: 'Hello', $body, ['related_type' => $type, 'related_id' => $id]);
                if (!$res['ok']) {
                    throw new \RuntimeException($res['error'] ?? 'Email failed');
                }
                if ($type === 'lead' && ($a['to'] ?? 'record') === 'record') {
                    Activity::log('lead', $id, 'email', 'Automated email: ' . $r('subject'), strip_tags($body), ['to' => $to, 'automation' => true], null);
                    LeadService::touch($id);
                }
                return "Email sent to $to";

            case 'send_whatsapp':
                $phone = ($a['to'] ?? 'record') === 'owner'
                    ? DB::value('SELECT phone FROM users WHERE id = ? AND organization_id = ?', [$subject['owner_id'] ?? 0, Tenant::id()])
                    : ($subject['phone'] ?? null);
                if (!$phone) {
                    throw new \RuntimeException('No phone number');
                }
                $msg = !empty($a['template'])
                    ? ['template' => $a['template'], 'language' => $a['language'] ?? 'en_US', 'params' => array_filter(array_map(fn ($p) => Context::render(trim($p), $type, $subject), explode(',', (string) ($a['params'] ?? ''))), 'strlen')]
                    : ['text' => $r('text')];
                $res = Channels::whatsapp((string) $phone, $msg, ['related_type' => $type, 'related_id' => $id]);
                if (!$res['ok']) {
                    throw new \RuntimeException($res['error'] ?? 'WhatsApp failed');
                }
                if ($type === 'lead') {
                    Activity::log('lead', $id, 'whatsapp', 'Automated WhatsApp sent', $msg['text'] ?? ('Template: ' . $a['template']), ['automation' => true], null);
                }
                return 'WhatsApp sent';

            case 'send_sms':
                $phone = $subject['phone'] ?? null;
                if (!$phone) {
                    throw new \RuntimeException('No phone number');
                }
                $res = Channels::sms((string) $phone, $r('text'), ['related_type' => $type, 'related_id' => $id]);
                if (!$res['ok']) {
                    throw new \RuntimeException($res['error'] ?? 'SMS failed');
                }
                if ($type === 'lead') {
                    Activity::log('lead', $id, 'sms', 'Automated SMS sent', $r('text'), ['automation' => true], null);
                }
                return 'SMS sent';

            case 'create_task':
                $assignee = ($a['assign_to'] ?? 'owner') === 'owner' ? ($subject['owner_id'] ?? null) : ((int) ($a['user_id'] ?? 0) ?: null);
                $relType = in_array($type, ['lead', 'deal', 'contact'], true) ? $type : null;
                $taskId = DB::insert('tasks', [
                    'organization_id' => Tenant::id(), 'title' => mb_substr($r('title', 'Follow up') ?: 'Follow up', 0, 190), 'description' => $r('description') ?: null,
                    'type' => in_array($a['task_type'] ?? 'todo', ['todo', 'call', 'email', 'meeting', 'follow_up', 'whatsapp'], true) ? ($a['task_type'] ?? 'todo') : 'todo',
                    'priority' => in_array($a['priority'] ?? 'medium', ['low', 'medium', 'high', 'urgent'], true) ? ($a['priority'] ?? 'medium') : 'medium',
                    'status' => 'pending', 'due_at' => gmdate('Y-m-d H:i:s', time() + 60 * max(0, (int) ($a['due_minutes'] ?? 60))),
                    'assigned_to' => $assignee, 'related_type' => $relType, 'related_id' => $relType ? $id : null,
                    'created_at' => DB::now(), 'updated_at' => DB::now(),
                ]);
                if ($assignee) {
                    Notifier::notify((int) $assignee, 'task.assigned', 'New task: ' . $r('title', 'Follow up'), 'Created by automation', '/tasks?task=' . $taskId, false);
                }
                return 'Task #' . $taskId . ' created';

            case 'update_lead':
                self::requireType($type, 'lead');
                $field = $a['field'] ?? '';
                $value = $a['value'] ?? null;
                $map = ['status_id' => 'status_id', 'priority' => 'priority', 'owner_id' => 'owner_id', 'product_id' => 'product_id', 'next_follow_up_minutes' => null, 'score_add' => null];
                if (!array_key_exists($field, $map)) {
                    throw new \RuntimeException('Unsupported field ' . $field);
                }
                if ($field === 'next_follow_up_minutes') {
                    LeadService::update($id, ['next_follow_up_at' => gmdate('Y-m-d H:i:s', time() + 60 * (int) $value)], false);
                    return 'Follow-up scheduled';
                }
                if ($field === 'score_add') {
                    DB::query('UPDATE leads SET score = LEAST(100, GREATEST(0, score + ?)) WHERE id = ? AND organization_id = ?', [(int) $value, $id, Tenant::id()]);
                    return 'Score adjusted by ' . (int) $value;
                }
                LeadService::update($id, [$field => $value], true);
                return "Updated $field";

            case 'add_note':
                $notable = in_array($type, ['lead', 'deal', 'contact'], true) ? $type : null;
                if (!$notable) {
                    return 'Skipped: notes not supported for ' . $type;
                }
                DB::insert('notes', ['organization_id' => Tenant::id(), 'notable_type' => $notable, 'notable_id' => $id, 'body' => $r('body'), 'created_at' => DB::now(), 'updated_at' => DB::now()]);
                Activity::log($notable, $id, 'automation', 'Automation note', $r('body'), [], null);
                return 'Note added';

            case 'convert_lead':
                self::requireType($type, 'lead');
                $res = LeadService::convert($id, ['create_deal' => !empty($a['create_deal'])]);
                return 'Converted to customer #' . $res['customer_id'];

            case 'webhook':
                $target = (string) ($a['url'] ?? '');
                self::assertPublicUrl($target);
                $res = Http::post($target, ['json' => ['event' => $ctx['event'] ?? null, 'type' => $type, 'data' => self::publicPayload($subject)], 'timeout' => 10, 'public_only' => true]);
                if ($res['status'] < 200 || $res['status'] >= 300) {
                    throw new \RuntimeException('Webhook returned HTTP ' . $res['status'] . ($res['error'] ? ' ' . $res['error'] : ''));
                }
                return 'Webhook delivered (HTTP ' . $res['status'] . ')';

            default:
                throw new \RuntimeException('Unknown action ' . ($a['type'] ?? '(none)'));
        }
    }

    private static function requireType(string $type, string $expected): void
    {
        if ($type !== $expected) {
            throw new \RuntimeException("This action only works on $expected records");
        }
    }

    /** Block SSRF: only http(s) to public IPs. */
    public static function assertPublicUrl(string $url): void
    {
        try {
            Http::publicTarget($url);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Webhook ' . lcfirst($e->getMessage()));
        }
    }

    /**
     * Fields an outbound webhook may carry. Anything else on the record (internal ids, owner email, consent
     * metadata, Meta raw answers, tokens, soft-delete flags, columns added in the future...) is never sent.
     */
    public const PAYLOAD_FIELDS = [
        'id', 'first_name', 'last_name', 'full_name', 'contact_name', 'email', 'phone', 'mobile', 'company_name', 'job_title',
        'city', 'state', 'country', 'title', 'status', 'status_name', 'stage_name', 'pipeline_name', 'source_name', 'product_name',
        'priority', 'value', 'currency', 'score', 'owner_name', 'expected_close_date', 'due_at', 'won_at', 'lost_at', 'created_at',
        'custom', 'meta_campaign_name', 'meta_adset_name', 'meta_ad_name', 'meta_platform', 'utm_source', 'utm_medium', 'utm_campaign',
    ];

    public static function publicPayload(array $s): array
    {
        $out = [];
        foreach (self::PAYLOAD_FIELDS as $k) {
            if (array_key_exists($k, $s)) {
                $out[$k] = $s[$k];
            }
        }
        if (isset($out['custom']) && is_string($out['custom'])) {
            $out['custom'] = json_decode($out['custom'], true);
        }
        return $out;
    }
}
