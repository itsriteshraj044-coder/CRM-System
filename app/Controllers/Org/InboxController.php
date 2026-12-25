<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\Validator;
use App\Services\Activity;
use App\Services\Audit;
use App\Services\Comm\Channels;
use App\Services\Comm\Mailer;
use App\Services\Inbox;
use App\Services\LeadService;
use App\Services\Notifier;
use App\Services\TenantGuard;

/**
 * Unified Inbox: two-pane list of conversations (email / WhatsApp / SMS) and a chat view with reply box.
 * Visibility: threads assigned to the user or linked to a record whose owner is inside the user's data scope;
 * anything else is a 404 (no existence leak).
 */
final class InboxController extends Controller
{
    public const BOXES = ['' => 'Open', 'unread' => 'Unread', 'mine' => 'Mine', 'closed' => 'Closed'];
    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        Auth::authorize('inbox.view');
        return $this->page($request, null);
    }

    public function show(Request $request, int $id): Response
    {
        Auth::authorize('inbox.view');
        $thread = $this->visible($id);
        Inbox::markRead($id); // per-user read state: other users keep their own unread messages
        if ((int) $thread['unread_count'] > 0) {
            // Legacy shared counter ("nobody has opened this yet").
            DB::update('inbox_threads', ['unread_count' => 0], ['id' => $id, 'organization_id' => Tenant::id()]);
            $thread['unread_count'] = 0;
        }
        return $this->page($request, $thread);
    }

    private function visible(int $id): array
    {
        $t = Inbox::findVisible($id);
        if (!$t) {
            throw new HttpException(404, 'Conversation not found.');
        }
        return $t;
    }

    private function page(Request $request, ?array $thread): Response
    {
        Inbox::sync(Tenant::id(), 300); // pick up messages sent since the last cron run
        $org = Tenant::id();
        $channel = isset(Inbox::CHANNELS[$request->str('channel')]) ? $request->str('channel') : '';
        $box = array_key_exists($request->str('box'), self::BOXES) ? $request->str('box') : '';
        $search = mb_substr($request->str('q'), 0, 100);
        $page = max(1, $request->int('page', 1));

        [$scope, $params] = Inbox::scopeCondition();
        $where = ['t.organization_id = ?', $scope];
        array_unshift($params, $org);
        if ($channel !== '') {
            $where[] = 't.channel = ?';
            $params[] = $channel;
        }
        switch ($box) {
            case 'unread':
                $where[] = "t.status = 'open' AND " . Inbox::UNREAD_COND;
                break;
            case 'mine':
                $where[] = "t.status = 'open' AND t.assigned_to = ?";
                $params[] = Auth::id();
                break;
            case 'closed':
                $where[] = "t.status = 'closed'";
                break;
            default:
                $where[] = "t.status = 'open'";
        }
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = "(t.address LIKE ? OR t.display_name LIKE ? OR t.last_preview LIKE ? OR il.full_name LIKE ? OR icu.name LIKE ? OR CONCAT_WS(' ', ic.first_name, ic.last_name) LIKE ?)";
            array_push($params, $like, $like, $like, $like, $like, $like);
        }
        $rows = DB::select(
            'SELECT t.*, ' . Inbox::RECORD_COLUMNS . ', u.name AS assignee_name, IF(' . Inbox::UNREAD_COND . ', ' . Inbox::UNREAD_COUNT . ', 0) AS my_unread
             FROM inbox_threads t ' . Inbox::RECORD_JOINS . ' ' . Inbox::readJoin() . '
             LEFT JOIN users u ON u.id = t.assigned_to
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY t.last_message_at IS NULL, t.last_message_at DESC, t.id DESC
             LIMIT ' . (self::PER_PAGE + 1) . ' OFFSET ' . (($page - 1) * self::PER_PAGE),
            $params
        );
        $more = count($rows) > self::PER_PAGE;
        $rows = array_slice($rows, 0, self::PER_PAGE);

        $data = [
            'title' => 'Inbox', 'threads' => $rows, 'more' => $more, 'page' => $page, 'thread' => $thread,
            'filters' => array_filter(['channel' => $channel, 'box' => $box, 'q' => $search], fn ($v) => $v !== ''),
            'channel' => $channel, 'box' => $box, 'search' => $search, 'unread' => Inbox::unreadCounts(),
            'messages' => [], 'users' => [], 'reply' => null, 'windowLeft' => 0, 'smsWebhook' => null,
        ];
        // Admins see the Twilio inbound SMS webhook URL (the per-organization key is generated on first view).
        if (Modules::enabled('sms') && Auth::can('integrations.manage')) {
            $data['smsWebhook'] = Inbox::smsWebhookUrl((string) Inbox::smsWebhookKey());
        }
        if ($thread) {
            $messages = DB::select(
                'SELECT m.id, m.channel, m.direction, m.subject, m.body, m.status, m.error, m.user_id, m.created_at, u.name AS user_name
                 FROM message_logs m LEFT JOIN users u ON u.id = m.user_id
                 WHERE m.organization_id = ? AND m.thread_id = ? ORDER BY m.created_at DESC, m.id DESC LIMIT 200',
                [$org, (int) $thread['id']]
            );
            $messages = array_reverse($messages);
            $events = Inbox::events((int) $thread['id']);
            if ($events) {
                // System notes (opt-out / opt-in) interleaved with the messages by time; usort is stable.
                $first = $messages[0]['created_at'] ?? null;
                foreach ($events as $ev) {
                    if (count($messages) < 200 || $first === null || $ev['created_at'] >= $first) {
                        $messages[] = ['kind' => 'event'] + $ev;
                    }
                }
                usort($messages, fn ($a, $b) => strcmp((string) $a['created_at'], (string) $b['created_at']));
            }
            $data['messages'] = $messages;
            $data['users'] = DB::select("SELECT id, name FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY name", [$org]);
            $data['reply'] = self::replyState($thread);
            $data['windowLeft'] = $thread['channel'] === 'whatsapp' ? Inbox::whatsappWindowLeft($thread) : 0;
        }
        return $this->view('org/inbox/index', $data);
    }

    /** Whether the current user may reply on this thread, and why not. @return array{ok:bool, reason:?string} */
    private static function replyState(array $thread): array
    {
        [$label, , , $module] = Inbox::CHANNELS[$thread['channel']];
        if (!Auth::can('inbox.reply') || !Auth::can('communication.send')) {
            return ['ok' => false, 'reason' => 'You can read this conversation but your role cannot send messages.'];
        }
        if (!Modules::enabled($module)) {
            return ['ok' => false, 'reason' => "$label is not enabled for your organization, so replies cannot be sent from here."];
        }
        return ['ok' => true, 'reason' => null];
    }

    public function reply(Request $request, int $id): Response
    {
        Auth::authorize('inbox.reply');
        Auth::authorize('communication.send');
        $t = $this->visible($id);
        $state = self::replyState($t);
        if (!$state['ok']) {
            throw new HttpException(403, (string) $state['reason']);
        }
        $back = '/inbox/' . $id;
        $data = Validator::validate($request->all(), [
            'body' => 'nullable|max:20000', 'subject' => 'nullable|max:200',
            'template' => 'nullable|max:120|regex:/^[a-z0-9_]+$/', 'language' => 'nullable|max:20|regex:/^[A-Za-z_]+$/', 'params' => 'nullable|max:1000',
        ], ['template' => 'Template name']);
        $body = trim((string) ($data['body'] ?? ''));
        $template = trim((string) ($data['template'] ?? ''));
        $related = $t['record_exists'] ? ['related_type' => $t['related_type'], 'related_id' => (int) $t['related_id']] : [];
        $address = (string) $t['address'];

        if ($t['channel'] === 'whatsapp' && $template === '' && Inbox::whatsappWindowLeft($t) <= 0) {
            return $this->fail($request, $back, 'WhatsApp only allows free-form replies within 24 hours of the customer\'s last message. Send an approved message template instead.');
        }
        if ($template === '' && $body === '') {
            return $this->fail($request, $back, 'Write a message first.');
        }

        switch ($t['channel']) {
            case 'email':
                $subject = trim((string) ($data['subject'] ?? '')) ?: self::replySubject($t);
                $res = Mailer::send($address, $subject, nl2br(e($body)), $related + ['user_id' => Auth::id(), 'reply_to' => Auth::user()['email'] ?? null]);
                $logBody = $body;
                break;
            case 'whatsapp':
                $msg = $template !== ''
                    ? ['template' => $template, 'language' => ($data['language'] ?? '') ?: 'en_US', 'params' => array_values(array_filter(array_map('trim', explode(',', (string) ($data['params'] ?? ''))), 'strlen'))]
                    : ['text' => $body];
                $res = Channels::whatsapp($address, $msg, $related + ['user_id' => Auth::id()]);
                $logBody = $msg['text'] ?? ('Template: ' . $template);
                break;
            default:
                $res = Channels::sms($address, $body, $related + ['user_id' => Auth::id()]);
                $logBody = $body;
        }
        Inbox::attachSent((int) $res['log_id'], $id);

        $label = Inbox::CHANNELS[$t['channel']][0];
        if ($related) {
            Activity::log($related['related_type'], $related['related_id'], $t['channel'], $label . ($res['ok'] ? ' sent' : ' failed') . ' (inbox)', $logBody, array_filter(['to' => Inbox::displayAddress($t['channel'], $address), 'error' => $res['error'], 'log_id' => $res['log_id']]));
            if ($res['ok'] && $related['related_type'] === 'lead') {
                LeadService::touch($related['related_id']);
            }
        }
        if ($request->wantsJson()) {
            return $this->json(['ok' => $res['ok'], 'message' => $res['ok'] ? 'Message sent.' : $res['error']], $res['ok'] ? 200 : 422);
        }
        return $res['ok'] ? $this->redirect($back, 'Message sent.') : $this->redirect($back, 'Message could not be sent: ' . $res['error'], 'error');
    }

    private function fail(Request $request, string $back, string $message): Response
    {
        if ($request->wantsJson()) {
            return $this->json(['ok' => false, 'message' => $message], 422);
        }
        return $this->redirect($back, $message, 'error');
    }

    private static function replySubject(array $t): string
    {
        $last = (string) DB::value("SELECT subject FROM message_logs WHERE organization_id = ? AND thread_id = ? AND subject IS NOT NULL AND subject <> '' ORDER BY id DESC LIMIT 1", [Tenant::id(), (int) $t['id']]);
        if ($last !== '') {
            return preg_match('/^re:/i', $last) ? $last : 'Re: ' . $last;
        }
        return 'Message from ' . (Tenant::org()['name'] ?? platform_name());
    }

    public function assign(Request $request, int $id): Response
    {
        Auth::authorize('inbox.reply');
        $t = $this->visible($id);
        $to = TenantGuard::id('users', $request->str('assigned_to'), 'assigned_to', 'Assignee');
        if ($to !== null && DB::value("SELECT status FROM users WHERE id = ? AND organization_id = ?", [$to, Tenant::id()]) !== 'active') {
            return $this->fail($request, '/inbox/' . $id, 'That user is not active.');
        }
        $from = $t['assigned_to'] ? (int) $t['assigned_to'] : null;
        if ($from !== $to) {
            DB::update('inbox_threads', ['assigned_to' => $to, 'updated_at' => DB::now()], ['id' => $id, 'organization_id' => Tenant::id()]);
            $name = $to ? (string) DB::value('SELECT name FROM users WHERE id = ?', [$to]) : 'nobody';
            $who = $t['record_name'] ?: ($t['display_name'] ?: Inbox::displayAddress($t['channel'], $t['address']));
            Audit::log('inbox.assigned', 'inbox_thread', $id, 'Conversation with ' . $who . ' assigned to ' . $name, ['assigned_to' => ['from' => $from, 'to' => $to]]);
            if ($to && $to !== Auth::id()) {
                Notifier::notify($to, 'inbox.assigned', 'Conversation assigned to you: ' . $who, Inbox::CHANNELS[$t['channel']][0] . ' conversation assigned by ' . (Auth::user()['name'] ?? 'a colleague') . '.', '/inbox/' . $id, false);
            }
        }
        // The user may have handed the thread to someone outside their own scope.
        $dest = Inbox::findVisible($id) ? '/inbox/' . $id : '/inbox';
        return $this->done($request, $to ? 'Conversation assigned.' : 'Conversation unassigned.', $dest);
    }

    public function status(Request $request, int $id): Response
    {
        Auth::authorize('inbox.reply');
        $t = $this->visible($id);
        $status = $request->str('status');
        if (!in_array($status, ['open', 'closed'], true)) {
            throw new HttpException(422, 'Invalid status.');
        }
        if ($status !== $t['status']) {
            DB::update('inbox_threads', ['status' => $status, 'closed_at' => $status === 'closed' ? DB::now() : null, 'unread_count' => $status === 'closed' ? 0 : (int) $t['unread_count'], 'updated_at' => DB::now()], ['id' => $id, 'organization_id' => Tenant::id()]);
            $who = $t['record_name'] ?: ($t['display_name'] ?: Inbox::displayAddress($t['channel'], $t['address']));
            Audit::log($status === 'closed' ? 'inbox.closed' : 'inbox.reopened', 'inbox_thread', $id, ($status === 'closed' ? 'Closed' : 'Reopened') . ' conversation with ' . $who);
        }
        return $this->done($request, $status === 'closed' ? 'Conversation closed.' : 'Conversation reopened.', $status === 'closed' ? '/inbox' : '/inbox/' . $id);
    }

    public function read(Request $request, int $id): Response
    {
        Auth::authorize('inbox.view');
        $t = $this->visible($id);
        $unread = $request->bool('unread');
        // Per user: only the current user's read state changes.
        $unread ? Inbox::markUnread($id) : Inbox::markRead($id);
        DB::update('inbox_threads', ['unread_count' => $unread ? max(1, (int) $t['unread_count']) : 0], ['id' => $id, 'organization_id' => Tenant::id()]);
        return $this->done($request, $unread ? 'Marked as unread.' : 'Marked as read.', $unread ? '/inbox' : '/inbox/' . $id);
    }

    /** Small JSON endpoint for the topbar badge: the current user's unread conversations / messages. */
    public function unreadCount(Request $request): Response
    {
        Auth::authorize('inbox.view');
        return $this->json(Inbox::unreadCounts());
    }
}
