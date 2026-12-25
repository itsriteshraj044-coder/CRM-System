<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Logger;
use App\Core\Modules;
use App\Core\Settings;
use App\Core\Tenant;

/**
 * Unified Inbox: groups every message_logs row into one thread per (organization, channel, counterpart address).
 *
 *  - Outbound messages are written to message_logs by Mailer / Channels as before; sync()/attach() pick up rows that
 *    have no thread yet (lazily when the inbox loads and every minute from App\Jobs\InboxSync). thread_id = 0 marks
 *    rows that were examined and deliberately left out (platform mail, notification emails to staff, bad address).
 *  - Inbound WhatsApp messages arrive through /webhooks/whatsapp (receiveWhatsApp) and are threaded immediately.
 *  - Threads link to the lead / contact / customer that owns the address; visibility follows that record's owner
 *    (data scope) or the thread assignee.
 */
final class Inbox
{
    /** channel => [label, lucide icon, colour, feature module that must be enabled to reply] */
    public const CHANNELS = [
        'email' => ['Email', 'mail', '#6366f1', 'email'],
        'whatsapp' => ['WhatsApp', 'message-circle', '#22c55e', 'whatsapp'],
        'sms' => ['SMS', 'smartphone', '#0ea5e9', 'sms'],
    ];

    public const RELATED = [
        'lead' => ['Lead', '/leads/', 'user-round'],
        'contact' => ['Contact', '/contacts/', 'contact'],
        'customer' => ['Customer', '/customers/', 'building-2'],
    ];

    /** Meta's customer-service window: free-form WhatsApp messages only within 24h of the customer's last message. */
    public const WHATSAPP_WINDOW = 86400;

    /** Joins that resolve the linked record of thread alias "t" (soft-deleted records count as unlinked). */
    public const RECORD_JOINS = "LEFT JOIN leads il ON t.related_type = 'lead' AND il.id = t.related_id AND il.organization_id = t.organization_id AND il.deleted_at IS NULL
        LEFT JOIN contacts ic ON t.related_type = 'contact' AND ic.id = t.related_id AND ic.organization_id = t.organization_id AND ic.deleted_at IS NULL
        LEFT JOIN customers icu ON t.related_type = 'customer' AND icu.id = t.related_id AND icu.organization_id = t.organization_id AND icu.deleted_at IS NULL";

    public const RECORD_COLUMNS = "COALESCE(il.full_name, IF(ic.id IS NULL, NULL, CONCAT_WS(' ', ic.first_name, ic.last_name)), icu.name) AS record_name,
        COALESCE(il.owner_id, ic.owner_id, icu.owner_id) AS record_owner_id, COALESCE(il.id, ic.id, icu.id) AS record_exists";

    // ------------------------------------------------------------------ addresses

    /** Normalized thread address: lowercased email, or phone digits (E.164 without "+", no leading zeros). */
    public static function normalizeAddress(string $channel, ?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || $raw === 'erased') {
            return null;
        }
        if ($channel === 'email') {
            $email = mb_strtolower($raw);
            return filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 190) : null;
        }
        $digits = ltrim((string) preg_replace('/\D+/', '', $raw), '0');
        return strlen($digits) >= 7 && strlen($digits) <= 20 ? $digits : null;
    }

    /** Human display of an address: phone numbers get their "+" back. */
    public static function displayAddress(string $channel, string $address): string
    {
        return $channel === 'email' ? $address : '+' . $address;
    }

    /** Plain-text version of a stored message body (emails are stored as HTML). */
    public static function plainText(?string $body, string $channel): string
    {
        $body = (string) $body;
        if ($channel === 'email' || preg_match('/<[a-z][^>]*>/i', $body)) {
            $body = (string) preg_replace('#<(script|style|head)\b.*?</\1>#si', '', $body);
            $body = (string) preg_replace('#<br\s*/?>#i', "\n", $body);
            $body = (string) preg_replace('#</(p|div|li|tr|h[1-6])>#i', "\n", $body);
            $body = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $body = (string) preg_replace("/[ \t]+/", ' ', $body);
            $body = (string) preg_replace("/\n\s*\n\s*\n+/", "\n\n", $body);
        }
        return trim($body);
    }

    private static function preview(array $log): string
    {
        $text = self::plainText($log['body'] ?? '', (string) $log['channel']);
        if ($log['channel'] === 'email' && !empty($log['subject'])) {
            $text = $log['subject'] . ' — ' . $text;
        }
        return mb_substr((string) preg_replace('/\s+/', ' ', $text), 0, 255);
    }

    // ------------------------------------------------------------------ threading

    /** Thread the not-yet-threaded message_logs rows of one organization (lazy sync on inbox load). */
    public static function sync(int $orgId, int $limit = 500): int
    {
        $rows = DB::select('SELECT * FROM message_logs WHERE thread_id IS NULL AND organization_id = ? ORDER BY id LIMIT ' . max(1, $limit), [$orgId]);
        $n = 0;
        foreach ($rows as $row) {
            $n += Tenant::run($orgId, fn () => self::attach($row)) ? 1 : 0;
        }
        return $n;
    }

    /** Thread not-yet-threaded rows of every organization (cron job). */
    public static function syncAll(int $limit = 2000): array
    {
        $out = ['threaded' => 0, 'skipped' => 0];
        $rows = DB::select('SELECT * FROM message_logs WHERE thread_id IS NULL ORDER BY id LIMIT ' . max(1, $limit));
        foreach ($rows as $row) {
            if (!$row['organization_id']) {
                DB::query('UPDATE message_logs SET thread_id = 0 WHERE id = ? AND thread_id IS NULL', [$row['id']]);
                $out['skipped']++;
                continue;
            }
            try {
                $ok = Tenant::run((int) $row['organization_id'], fn () => self::attach($row));
                $out[$ok ? 'threaded' : 'skipped']++;
            } catch (\Throwable $e) {
                // Never let one bad row block the queue behind it.
                DB::query('UPDATE message_logs SET thread_id = 0 WHERE id = ? AND thread_id IS NULL', [$row['id']]);
                Logger::error('inbox sync failed for message ' . $row['id'] . ': ' . $e->getMessage(), [], 'cron');
                $out['skipped']++;
            }
        }
        return $out;
    }

    /**
     * Attach one message_logs row (current tenant) to its thread, creating the thread when needed.
     * Returns the thread id, or null when the row is not a conversation (marked thread_id = 0).
     */
    public static function attach(array $log): ?int
    {
        $orgId = Tenant::id();
        if ((int) $log['organization_id'] !== $orgId || !isset(self::CHANNELS[$log['channel']])) {
            return null;
        }
        $address = self::normalizeAddress((string) $log['channel'], (string) $log['recipient']);
        if ($address === null || ($log['channel'] === 'email' && self::isStaffEmail($address))) {
            DB::query('UPDATE message_logs SET thread_id = 0 WHERE id = ? AND thread_id IS NULL', [$log['id']]);
            return null;
        }
        $related = null;
        if (isset(self::RELATED[$log['related_type'] ?? '']) && !empty($log['related_id'])) {
            $related = self::recordById((string) $log['related_type'], (int) $log['related_id']);
        }
        $threadId = self::threadFor((string) $log['channel'], $address, $related);
        $claimed = DB::query('UPDATE message_logs SET thread_id = ? WHERE id = ? AND thread_id IS NULL', [$threadId, $log['id']])->rowCount();
        if ($claimed) {
            self::bump($threadId, $log);
        }
        return $threadId;
    }

    /** Emails to the organization's own users (notifications, password resets...) are not customer conversations. */
    private static function isStaffEmail(string $email): bool
    {
        static $cache = [];
        $key = Tenant::id() . '|' . $email;
        return $cache[$key] ??= (bool) DB::value('SELECT 1 FROM users WHERE organization_id = ? AND email = ? LIMIT 1', [Tenant::id(), $email]);
    }

    /**
     * Find or create the thread for an address (race-safe through the unique key). A known record links an
     * unlinked thread; otherwise a new thread is linked to the record that owns the address, if any.
     * @param array{type:string,id:int,name:string,owner_id:?int}|null $related
     */
    public static function threadFor(string $channel, string $address, ?array $related = null, ?string $displayName = null): int
    {
        $orgId = Tenant::id();
        $thread = DB::first('SELECT id, related_type, display_name FROM inbox_threads WHERE organization_id = ? AND channel = ? AND address = ?', [$orgId, $channel, $address]);
        if (!$thread) {
            $related ??= self::recordByAddress($channel, $address);
            $now = DB::now();
            DB::query(
                'INSERT INTO inbox_threads (organization_id, channel, address, display_name, related_type, related_id, status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, \'open\', ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
                [$orgId, $channel, $address, $related['name'] ?? ($displayName !== null && $displayName !== '' ? mb_substr($displayName, 0, 190) : null),
                    $related['type'] ?? null, $related['id'] ?? null, $now, $now]
            );
            return (int) DB::pdo()->lastInsertId();
        }
        $id = (int) $thread['id'];
        if ($related && !$thread['related_type']) {
            DB::update('inbox_threads', ['related_type' => $related['type'], 'related_id' => $related['id'], 'display_name' => $related['name'], 'updated_at' => DB::now()], ['id' => $id, 'organization_id' => $orgId]);
        } elseif (!$thread['display_name'] && $displayName) {
            DB::update('inbox_threads', ['display_name' => mb_substr($displayName, 0, 190)], ['id' => $id, 'organization_id' => $orgId]);
        }
        return $id;
    }

    /** Update thread counters / last message after a message was attached. */
    private static function bump(int $threadId, array $log): void
    {
        $inbound = ($log['direction'] ?? 'outbound') === 'inbound' ? 1 : 0;
        $at = (string) $log['created_at'];
        // MySQL applies SET assignments left to right, so last_message_at is compared before it is overwritten.
        DB::query(
            "UPDATE inbox_threads SET message_count = message_count + 1, unread_count = unread_count + ?,
                last_inbound_at = IF(? = 1 AND (last_inbound_at IS NULL OR last_inbound_at < ?), ?, last_inbound_at),
                status = IF(? = 1, 'open', status), closed_at = IF(? = 1, NULL, closed_at),
                last_preview = IF(last_message_at IS NULL OR last_message_at <= ?, ?, last_preview),
                last_direction = IF(last_message_at IS NULL OR last_message_at <= ?, ?, last_direction),
                last_message_at = IF(last_message_at IS NULL OR last_message_at <= ?, ?, last_message_at),
                updated_at = ?
             WHERE id = ? AND organization_id = ?",
            [$inbound, $inbound, $at, $at, $inbound, $inbound, $at, self::preview($log), $at, $inbound ? 'inbound' : 'outbound', $at, $at, DB::now(), $threadId, Tenant::id()]
        );
    }

    /** Attach a just-sent message (Mailer / Channels result) to a known thread. */
    public static function attachSent(int $logId, int $threadId): void
    {
        $log = DB::first('SELECT * FROM message_logs WHERE id = ? AND organization_id = ?', [$logId, Tenant::id()]);
        if ($log && DB::query('UPDATE message_logs SET thread_id = ? WHERE id = ? AND thread_id IS NULL', [$threadId, $logId])->rowCount()) {
            self::bump($threadId, $log);
        }
    }

    // ------------------------------------------------------------------ records

    /** @return array{type:string,id:int,name:string,owner_id:?int}|null */
    public static function recordById(string $type, int $id): ?array
    {
        $sql = match ($type) {
            'lead' => 'SELECT id, full_name AS name, owner_id FROM leads WHERE id = ? AND organization_id = ? AND deleted_at IS NULL',
            'contact' => "SELECT id, CONCAT_WS(' ', first_name, last_name) AS name, owner_id FROM contacts WHERE id = ? AND organization_id = ? AND deleted_at IS NULL",
            'customer' => 'SELECT id, name, owner_id FROM customers WHERE id = ? AND organization_id = ? AND deleted_at IS NULL',
            default => null,
        };
        $row = $sql ? DB::first($sql, [$id, Tenant::id()]) : null;
        return $row ? ['type' => $type, 'id' => (int) $row['id'], 'name' => (string) $row['name'], 'owner_id' => $row['owner_id'] ? (int) $row['owner_id'] : null] : null;
    }

    /**
     * The customer, contact or lead (in that order of preference) that owns an email address / phone number.
     * Phones match on their last 10 digits, ignoring formatting.
     * @return array{type:string,id:int,name:string,owner_id:?int}|null
     */
    public static function recordByAddress(string $channel, string $address): ?array
    {
        $org = Tenant::id();
        if ($channel === 'email') {
            $queries = [
                'customer' => ['SELECT id FROM customers WHERE organization_id = ? AND deleted_at IS NULL AND email = ? ORDER BY id DESC LIMIT 1', [$org, $address]],
                'contact' => ['SELECT id FROM contacts WHERE organization_id = ? AND deleted_at IS NULL AND email = ? ORDER BY id DESC LIMIT 1', [$org, $address]],
                'lead' => ['SELECT id FROM leads WHERE organization_id = ? AND deleted_at IS NULL AND email = ? ORDER BY id DESC LIMIT 1', [$org, $address]],
            ];
        } else {
            $digits = preg_replace('/\D+/', '', $address);
            if (strlen($digits) < 8) {
                return null;
            }
            $like = '%' . substr($digits, -10);
            $clean = fn (string $col) => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($col, ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
            $queries = [
                'customer' => ['SELECT id FROM customers WHERE organization_id = ? AND deleted_at IS NULL AND phone IS NOT NULL AND ' . $clean('phone') . ' LIKE ? ORDER BY id DESC LIMIT 1', [$org, $like]],
                'contact' => ['SELECT id FROM contacts WHERE organization_id = ? AND deleted_at IS NULL AND (' . $clean('phone') . ' LIKE ? OR ' . $clean('mobile') . ' LIKE ?) ORDER BY id DESC LIMIT 1', [$org, $like, $like]],
                'lead' => ['SELECT id FROM leads WHERE organization_id = ? AND deleted_at IS NULL AND phone IS NOT NULL AND ' . $clean('phone') . ' LIKE ? ORDER BY id DESC LIMIT 1', [$org, $like]],
            ];
        }
        foreach ($queries as $type => [$sql, $params]) {
            $id = DB::value($sql, $params);
            if ($id) {
                return self::recordById($type, (int) $id);
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ visibility

    /**
     * SQL condition (for thread alias "t" joined with RECORD_JOINS) restricting threads to the current user's
     * data scope: assigned to them, or linked to a record whose owner they may see.
     * @return array{0:string,1:array}
     */
    public static function scopeCondition(): array
    {
        $ids = Auth::visibleUserIds();
        if (!$ids) {
            return ['1 = 1', []];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = "(t.assigned_to = ? OR COALESCE(il.owner_id, ic.owner_id, icu.owner_id) IN ($in)";
        if (Auth::can('leads.assign')) {
            $sql .= ' OR (il.id IS NOT NULL AND il.owner_id IS NULL)'; // managers who assign leads also see unassigned ones
        }
        return [$sql . ')', [(int) Auth::id(), ...$ids]];
    }

    /** Load a thread of the current organization visible to the current user, or null. */
    public static function findVisible(int $id): ?array
    {
        [$scope, $params] = self::scopeCondition();
        return DB::first(
            'SELECT t.*, ' . self::RECORD_COLUMNS . ', u.name AS assignee_name FROM inbox_threads t ' . self::RECORD_JOINS . '
             LEFT JOIN users u ON u.id = t.assigned_to
             WHERE t.id = ? AND t.organization_id = ? AND ' . $scope,
            [$id, Tenant::id(), ...$params]
        );
    }

    /** Open threads with unread messages visible to the current user. */
    public static function unreadCounts(): array
    {
        [$scope, $params] = self::scopeCondition();
        $row = DB::first(
            "SELECT COUNT(*) AS threads, COALESCE(SUM(t.unread_count), 0) AS messages FROM inbox_threads t " . self::RECORD_JOINS . "
             WHERE t.organization_id = ? AND t.status = 'open' AND t.unread_count > 0 AND $scope",
            [Tenant::id(), ...$params]
        );
        return ['threads' => (int) ($row['threads'] ?? 0), 'messages' => (int) ($row['messages'] ?? 0)];
    }

    /** Whether a free-form WhatsApp message may be sent now; returns seconds left in the window (0 = closed). */
    public static function whatsappWindowLeft(array $thread): int
    {
        if (empty($thread['last_inbound_at'])) {
            return 0;
        }
        return max(0, strtotime($thread['last_inbound_at'] . ' UTC') + self::WHATSAPP_WINDOW - time());
    }

    // ------------------------------------------------------------------ inbound WhatsApp

    /**
     * Organization whose active WhatsApp integration uses this phone_number_id. Integration configs are encrypted,
     * so the decrypted map is cached in platform settings and rebuilt only when the set of integrations changes.
     */
    public static function orgForPhoneNumberId(string $phoneNumberId): ?int
    {
        static $memo = null;
        $rows = DB::select("SELECT id, organization_id, updated_at, MD5(COALESCE(config, '')) AS h FROM integrations WHERE provider = 'whatsapp' AND is_active = 1 ORDER BY id");
        $sig = md5(json_encode($rows));
        if (!$memo || $memo['sig'] !== $sig) {
            $cached = Settings::platform('inbox.whatsapp_numbers');
            if (is_array($cached) && ($cached['sig'] ?? '') === $sig && is_array($cached['map'] ?? null)) {
                $memo = $cached;
            } else {
                $map = [];
                foreach (DB::select("SELECT organization_id, config FROM integrations WHERE provider = 'whatsapp' AND is_active = 1 ORDER BY id") as $r) {
                    try {
                        $pid = (string) (Crypto::decryptArray($r['config'])['phone_number_id'] ?? '');
                    } catch (\Throwable) {
                        continue;
                    }
                    if ($pid !== '' && !isset($map[$pid])) {
                        $map[$pid] = (int) $r['organization_id'];
                    }
                }
                $memo = ['sig' => $sig, 'map' => $map];
                Settings::setPlatform('inbox.whatsapp_numbers', $memo);
            }
        }
        $org = $memo['map'][$phoneNumberId] ?? null;
        return $org ? (int) $org : null;
    }

    /**
     * Process a verified WhatsApp Cloud API webhook payload: store inbound messages and apply delivery statuses.
     * Idempotent (Meta retries deliveries): inbound messages are de-duplicated on their wamid.
     */
    public static function receiveWhatsApp(array $payload): array
    {
        $out = ['messages' => 0, 'statuses' => 0, 'ignored' => 0];
        if (($payload['object'] ?? '') !== 'whatsapp_business_account') {
            $out['ignored']++;
            return $out;
        }
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $pid = (string) ($value['metadata']['phone_number_id'] ?? '');
                if (($change['field'] ?? '') !== 'messages' || $pid === '') {
                    $out['ignored']++;
                    continue;
                }
                $orgId = self::orgForPhoneNumberId($pid);
                if (!$orgId || !self::orgAcceptsInbound($orgId)) {
                    $out['ignored']++;
                    continue;
                }
                Tenant::run($orgId, function () use ($value, &$out) {
                    $names = [];
                    foreach ((array) ($value['contacts'] ?? []) as $c) {
                        if (isset($c['wa_id'])) {
                            $names[(string) $c['wa_id']] = (string) ($c['profile']['name'] ?? '');
                        }
                    }
                    foreach ((array) ($value['messages'] ?? []) as $m) {
                        if (is_array($m) && self::storeInbound($m, $names)) {
                            $out['messages']++;
                        }
                    }
                    foreach ((array) ($value['statuses'] ?? []) as $s) {
                        if (is_array($s) && self::applyStatus($s)) {
                            $out['statuses']++;
                        }
                    }
                });
            }
        }
        return $out;
    }

    private static function orgAcceptsInbound(int $orgId): bool
    {
        $status = DB::value('SELECT status FROM organizations WHERE id = ? AND deleted_at IS NULL', [$orgId]);
        return in_array($status, ['active', 'trial'], true) && Modules::enabled('inbox', $orgId) && Modules::enabled('whatsapp', $orgId);
    }

    /** Text of an inbound WhatsApp message; media and other types become a readable placeholder. */
    public static function inboundText(array $m): string
    {
        $type = (string) ($m['type'] ?? 'text');
        $caption = fn (string $label) => '[' . $label . ']' . (!empty($m[$type]['caption']) ? ' ' . $m[$type]['caption'] : '');
        return match ($type) {
            'text' => (string) ($m['text']['body'] ?? ''),
            'image' => $caption('Image'),
            'video' => $caption('Video'),
            'audio' => '[Voice message]',
            'document' => '[Document' . (!empty($m['document']['filename']) ? ': ' . $m['document']['filename'] : '') . ']' . (!empty($m['document']['caption']) ? ' ' . $m['document']['caption'] : ''),
            'sticker' => '[Sticker]',
            'location' => '[Location' . (isset($m['location']['latitude'], $m['location']['longitude']) ? ': ' . $m['location']['latitude'] . ', ' . $m['location']['longitude'] : '') . (!empty($m['location']['name']) ? ' — ' . $m['location']['name'] : '') . ']',
            'contacts' => '[Contact card]',
            'button' => (string) ($m['button']['text'] ?? '[Button reply]'),
            'interactive' => (string) ($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? '[Interactive reply]'),
            'reaction' => '[Reaction ' . ($m['reaction']['emoji'] ?? '') . ']',
            default => '[Unsupported message type: ' . mb_substr($type, 0, 30) . ']',
        };
    }

    private static function storeInbound(array $m, array $names): bool
    {
        $orgId = Tenant::id();
        $wamid = mb_substr((string) ($m['id'] ?? ''), 0, 190);
        $from = self::normalizeAddress('whatsapp', (string) ($m['from'] ?? ''));
        if ($wamid === '' || $from === null) {
            return false;
        }
        if (DB::value("SELECT id FROM message_logs WHERE organization_id = ? AND direction = 'inbound' AND provider_message_id = ? LIMIT 1", [$orgId, $wamid])) {
            return false; // duplicate delivery
        }
        $ts = (int) ($m['timestamp'] ?? 0);
        $at = gmdate('Y-m-d H:i:s', $ts > 0 && $ts <= time() + 300 ? min($ts, time()) : time());
        $profile = trim($names[(string) ($m['from'] ?? '')] ?? '');

        $existed = (bool) DB::value("SELECT id FROM inbox_threads WHERE organization_id = ? AND channel = 'whatsapp' AND address = ?", [$orgId, $from]);
        $related = $existed ? null : self::recordByAddress('whatsapp', $from);
        $createdLead = false;
        if (!$existed && !$related) {
            $related = self::createLead($from, $profile);
            $createdLead = $related !== null;
        }
        $threadId = self::threadFor('whatsapp', $from, $related, $profile ?: null);
        $thread = DB::first('SELECT * FROM inbox_threads WHERE id = ? AND organization_id = ?', [$threadId, $orgId]);
        if ($existed && !$thread['related_type']) {
            // Older unlinked thread: the record may have been created since.
            if ($rec = self::recordByAddress('whatsapp', $from)) {
                self::threadFor('whatsapp', $from, $rec);
                $thread['related_type'] = $rec['type'];
                $thread['related_id'] = $rec['id'];
            }
        }

        $log = [
            'organization_id' => $orgId, 'channel' => 'whatsapp', 'direction' => 'inbound', 'recipient' => $from,
            'body' => mb_substr(self::inboundText($m), 0, 4096), 'status' => 'received', 'provider_message_id' => $wamid,
            'related_type' => $thread['related_type'] ?: null, 'related_id' => $thread['related_id'] ?: null, 'created_at' => $at,
        ];
        $logId = DB::insert('message_logs', $log + ['thread_id' => $threadId]);
        self::bump($threadId, $log + ['id' => $logId]);

        if ($thread['related_type']) {
            Activity::log((string) $thread['related_type'], (int) $thread['related_id'], 'whatsapp', 'WhatsApp received', $log['body'], ['from' => '+' . $from, 'log_id' => $logId], null);
            if ($thread['related_type'] === 'lead') {
                DB::update('leads', ['last_contacted_at' => $at], ['id' => (int) $thread['related_id'], 'organization_id' => $orgId]);
            }
        }
        if (!$createdLead || empty($related['owner_id'])) { // an assigned new lead already notified its owner (LeadService)
            self::notifyInbound($threadId, $log['body'], $profile ?: '+' . $from);
        }
        return true;
    }

    /** New lead for an unknown WhatsApp sender, when the organization has a "WhatsApp" lead source and room in its plan. */
    private static function createLead(string $digits, string $profile): ?array
    {
        $sourceId = LeadService::sourceIdBySlug('whatsapp');
        if (!$sourceId || !Billing\PlanLimits::canAdd('leads')) {
            return null;
        }
        try {
            $id = LeadService::create([
                'full_name' => $profile !== '' ? mb_substr($profile, 0, 190) : '+' . $digits,
                'phone' => '+' . $digits, 'source_id' => $sourceId,
                'description' => 'Started a WhatsApp conversation.',
            ], ['channel' => 'whatsapp', 'auto_assign' => true]);
        } catch (\Throwable $e) {
            Logger::error('inbox: could not create WhatsApp lead: ' . $e->getMessage(), [], 'meta');
            return null;
        }
        return self::recordById('lead', $id);
    }

    /** Bell notification to the thread assignee, else the linked record owner, else the organization admins. */
    private static function notifyInbound(int $threadId, string $body, string $from): void
    {
        $t = DB::first('SELECT * FROM inbox_threads WHERE id = ? AND organization_id = ?', [$threadId, Tenant::id()]);
        $userId = $t['assigned_to'] ? (int) $t['assigned_to'] : null;
        if (!$userId && $t['related_type']) {
            $userId = self::recordById((string) $t['related_type'], (int) $t['related_id'])['owner_id'] ?? null;
        }
        $title = 'WhatsApp from ' . ($t['display_name'] ?: $from);
        $text = mb_substr($body, 0, 200);
        if ($userId) {
            Notifier::notify($userId, 'inbox.message', $title, $text, '/inbox/' . $threadId, false);
        } elseif ((int) $t['message_count'] <= 1) {
            Notifier::notifyAdmins('inbox.message', $title, $text, '/inbox/' . $threadId); // only for the first message of an unowned conversation
        }
    }

    /** Delivery status callback for an outbound message (never downgrades read → delivered). */
    private static function applyStatus(array $s): bool
    {
        $rank = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];
        $status = (string) ($s['status'] ?? '');
        $wamid = (string) ($s['id'] ?? '');
        if ($wamid === '' || (!isset($rank[$status]) && $status !== 'failed')) {
            return false;
        }
        $row = DB::first("SELECT id, status FROM message_logs WHERE organization_id = ? AND direction = 'outbound' AND channel = 'whatsapp' AND provider_message_id = ? LIMIT 1", [Tenant::id(), mb_substr($wamid, 0, 190)]);
        if (!$row) {
            return false;
        }
        if ($status === 'failed') {
            $err = (string) ($s['errors'][0]['title'] ?? $s['errors'][0]['message'] ?? 'Delivery failed');
            DB::update('message_logs', ['status' => 'failed', 'error' => mb_substr($err, 0, 1000)], ['id' => $row['id']]);
            return true;
        }
        if (($rank[$row['status']] ?? -1) >= $rank[$status]) {
            return false;
        }
        DB::update('message_logs', ['status' => $status], ['id' => $row['id']]);
        return true;
    }
}
