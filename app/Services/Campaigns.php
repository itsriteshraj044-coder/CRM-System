<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\DB;
use App\Core\Modules;
use App\Core\Tenant;
use App\Models\Campaign;
use App\Services\Comm\Channels;
use App\Services\Comm\Mailer;

/**
 * Campaigns & message templates: placeholder rendering, audience resolution (filters + consent + opt-outs +
 * the sender's data scope), the recipient snapshot taken when sending starts, and batch delivery used by the
 * cron job App\Jobs\CampaignSender. Everything runs inside the current tenant (Tenant::id()).
 */
final class Campaigns
{
    public const CHANNELS = ['email' => 'Email', 'whatsapp' => 'WhatsApp', 'sms' => 'SMS'];
    public const ENTITIES = ['lead' => 'Leads', 'contact' => 'Contacts', 'customer' => 'Customers'];
    public const STATUSES = [
        'draft' => ['Draft', '#64748b'], 'scheduled' => ['Scheduled', '#2f80d1'], 'sending' => ['Sending', '#d98a0b'],
        'sent' => ['Sent', '#1f9d6b'], 'cancelled' => ['Cancelled', '#8f948c'], 'failed' => ['Failed', '#e2483d'],
    ];
    public const RECIPIENT_STATUSES = [
        'pending' => ['Pending', '#64748b'], 'sent' => ['Sent', '#1f9d6b'], 'failed' => ['Failed', '#e2483d'], 'skipped' => ['Skipped', '#d98a0b'],
    ];
    public const CUSTOMER_STATUSES = ['active' => 'Active', 'inactive' => 'Inactive', 'churned' => 'Churned'];
    /** Placeholder => sample value used by the live preview. */
    public const PLACEHOLDERS = [
        'first_name' => 'Priya', 'last_name' => 'Sharma', 'full_name' => 'Priya Sharma', 'company' => 'Acme Pvt Ltd',
        'city' => 'Mumbai', 'owner_name' => 'Sam Sales', 'org_name' => 'Your company',
    ];
    /** Messages sent per campaign per cron run. */
    public const BATCH = 200;
    /** Claimed rows older than this are treated as interrupted (marked failed, never re-sent). */
    private const STALE_CLAIM_SECONDS = 1800;
    /** Appended to SMS campaign messages unless switched off on the campaign. */
    public const SMS_OPTOUT_SUFFIX = 'Reply STOP to opt out';
    /** Most body parameters accepted for a WhatsApp template. */
    public const WA_MAX_PARAMS = 20;

    // ------------------------------------------------------------------ rendering

    /** Replace {{placeholder}} tokens with the recipient's values; unknown tokens are left untouched. */
    public static function render(string $text, array $vars): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function (array $m) use ($vars) {
            return array_key_exists($m[1], self::PLACEHOLDERS) ? trim((string) ($vars[$m[1]] ?? '')) : $m[0];
        }, $text);
    }

    /** Email HTML: the rendered plain-text body (escaped, line breaks kept) plus the unsubscribe footer. */
    public static function emailHtml(string $body, array $vars, ?string $unsubscribeUrl): string
    {
        $html = '<div style="font-size:15px;line-height:1.6">' . nl2br(e(self::render($body, $vars))) . '</div>';
        if ($unsubscribeUrl) {
            $html .= '<p style="margin-top:28px;font-size:12px;color:#8f948c">You are receiving this email from ' . e($vars['org_name'] ?? '')
                . '. <a href="' . e($unsubscribeUrl) . '" style="color:#8f948c">Unsubscribe</a> from marketing emails.</p>';
        }
        return $html;
    }

    /** SMS text as sent: rendered body plus the opt-out suffix (unless disabled or the body already mentions STOP). */
    public static function smsText(string $body, array $vars, bool $suffix): string
    {
        $text = self::render($body, $vars);
        if ($suffix && !preg_match('/\bSTOP\b/', $text)) {
            $text = rtrim($text) . "\n" . self::SMS_OPTOUT_SUFFIX;
        }
        return $text;
    }

    /**
     * Clean WhatsApp approved-template definition from input (wa_template[name], [language], [params][]).
     * Empty parameters are dropped (the order of the others is kept). Returns [template|null, error|null];
     * a missing name yields [null, null].
     * @return array{0: ?array{name:string, language:string, params:string[]}, 1: ?string}
     */
    public static function waTemplateFromInput(mixed $in): array
    {
        $in = is_array($in) ? $in : [];
        $name = is_scalar($in['name'] ?? null) ? strtolower(trim((string) $in['name'])) : '';
        if ($name === '') {
            return [null, null];
        }
        if (!preg_match('/^[a-z0-9_]{1,512}$/', $name)) {
            return [null, 'Template name may only contain lowercase letters, digits and underscores (as in WhatsApp Manager).'];
        }
        $lang = is_scalar($in['language'] ?? null) ? trim((string) $in['language']) : '';
        $lang = $lang === '' ? 'en_US' : $lang;
        if (!preg_match('/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/', $lang)) {
            return [null, 'Language code looks wrong (e.g. en_US, en, hi).'];
        }
        $params = [];
        $rawParams = $in['params'] ?? [];
        if (is_string($rawParams)) {
            $rawParams = preg_split('/\r?\n/', $rawParams) ?: []; // textarea: one parameter per line
        }
        foreach (is_array($rawParams) ? $rawParams : [] as $p) {
            if (!is_scalar($p) || trim((string) $p) === '') {
                continue;
            }
            if (mb_strlen(trim((string) $p)) > 1000) {
                return [null, 'Each template parameter can be at most 1000 characters.'];
            }
            $params[] = trim((string) $p);
        }
        if (count($params) > self::WA_MAX_PARAMS) {
            return [null, 'At most ' . self::WA_MAX_PARAMS . ' template parameters are supported.'];
        }
        return [['name' => $name, 'language' => $lang, 'params' => $params], null];
    }

    /** Channels::whatsapp() message for an approved template, parameters rendered for one recipient. */
    public static function waTemplateMessage(array $tpl, array $vars): array
    {
        $params = [];
        foreach ((array) ($tpl['params'] ?? []) as $p) {
            $v = trim(self::render((string) $p, $vars));
            $params[] = $v === '' ? '-' : mb_substr($v, 0, 1000); // Meta rejects empty parameters
        }
        return ['template' => (string) $tpl['name'], 'language' => (string) (($tpl['language'] ?? '') ?: 'en_US'), 'params' => $params];
    }

    /** Whether a campaign / template row carries an approved WhatsApp template (decoded array or JSON string). */
    public static function hasWaTemplate(array $row): bool
    {
        return !empty(self::waTemplateOf($row)['name']);
    }

    /** The wa_template of a campaign / template row as an array ([] when none). */
    public static function waTemplateOf(array $row): array
    {
        $t = $row['wa_template'] ?? null;
        if (is_string($t)) {
            $t = json_decode($t, true);
        }
        return is_array($t) ? $t : [];
    }

    // ------------------------------------------------------------------ entities & audience

    /** Audience entities whose module is enabled for the current organization. */
    public static function entities(): array
    {
        $out = [];
        foreach (self::ENTITIES as $k => $label) {
            $module = ['lead' => 'leads', 'contact' => 'contacts', 'customer' => 'customers'][$k];
            if (Modules::enabled($module)) {
                $out[$k] = $label;
            }
        }
        return $out;
    }

    /**
     * Clean audience definition from request input (audience[entity], audience[status_id] ...). Foreign ids are
     * checked against the current organization; filters that do not apply to the entity are dropped.
     */
    public static function audienceFromInput(mixed $in): array
    {
        $in = is_array($in) ? $in : [];
        $entities = self::entities();
        $entity = isset($entities[(string) ($in['entity'] ?? '')]) ? (string) $in['entity'] : (string) array_key_first($entities);
        $str = fn (string $k) => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';
        $id = fn (string $table, string $k, string $label) => TenantGuard::id($table, $str($k) !== '' ? $str($k) : null, "audience.$k", $label);
        $date = fn (string $k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $str($k)) && strtotime($str($k)) !== false ? $str($k) : null;
        $num = fn (string $k) => is_numeric($str($k)) ? max(-100000, min(100000, (int) $str($k))) : null;

        $a = [
            'entity' => $entity,
            'owner_id' => $id('users', 'owner_id', 'Owner'),
            'created_from' => $date('created_from'),
            'created_to' => $date('created_to'),
        ];
        if ($entity === 'lead') {
            $a['status_id'] = $id('lead_statuses', 'status_id', 'Lead status');
            $a['score_min'] = $num('score_min');
            $a['score_max'] = $num('score_max');
            $a['meta_only'] = !empty($in['meta_only']) && $str('meta_only') !== '0' ? 1 : null;
        }
        if ($entity === 'lead' || $entity === 'contact') {
            $a['source_id'] = $id('lead_sources', 'source_id', 'Source');
            $a['city'] = $str('city') !== '' ? mb_substr($str('city'), 0, 120) : null;
        }
        if ($entity === 'customer') {
            $a['customer_status'] = isset(self::CUSTOMER_STATUSES[$str('customer_status')]) ? $str('customer_status') : null;
        }
        return array_filter($a, fn ($v) => $v !== null);
    }

    /** [FROM ... , SELECT columns, consent expression] for an entity, all aliased as x. */
    private static function entitySql(string $entity): array
    {
        return match ($entity) {
            'contact' => [
                'contacts x LEFT JOIN companies co ON co.id = x.company_id LEFT JOIN users u ON u.id = x.owner_id',
                "x.id, x.first_name, x.last_name, CONCAT_WS(' ', x.first_name, x.last_name) AS full_name, co.name AS company, x.city, x.email, x.phone, x.mobile, u.name AS owner_name",
                'x.consent_marketing = 1',
            ],
            'customer' => [
                'customers x LEFT JOIN companies co ON co.id = x.company_id LEFT JOIN users u ON u.id = x.owner_id',
                "x.id, NULL AS first_name, NULL AS last_name, x.name AS full_name, COALESCE(co.name, IF(x.type = 'company', x.name, NULL)) AS company, NULL AS city, x.email, x.phone, NULL AS mobile, u.name AS owner_name",
                // Customers carry no consent flag: allowed, but opt-outs are still honoured.
                '1 = 1',
            ],
            default => [
                'leads x LEFT JOIN users u ON u.id = x.owner_id',
                'x.id, x.first_name, x.last_name, x.full_name, x.company_name AS company, x.city, x.email, x.phone, NULL AS mobile, u.name AS owner_name',
                'x.consent_marketing = 1',
            ],
        };
    }

    /** WHERE clause (org, not deleted, filters, data scope) and its parameters. @param int[] $scope [] = unrestricted */
    private static function whereSql(array $a, array $scope): array
    {
        $w = ['x.organization_id = ?', 'x.deleted_at IS NULL'];
        $p = [Tenant::id()];
        $entity = $a['entity'] ?? 'lead';
        $scope = array_values(array_filter(array_map('intval', $scope)));
        if ($scope) {
            $w[] = 'x.owner_id IN (' . implode(',', array_fill(0, count($scope), '?')) . ')';
            array_push($p, ...$scope);
        }
        if (!empty($a['owner_id'])) {
            $w[] = 'x.owner_id = ?';
            $p[] = (int) $a['owner_id'];
        }
        if (!empty($a['created_from']) && ($from = to_utc($a['created_from'] . ' 00:00:00'))) {
            $w[] = 'x.created_at >= ?';
            $p[] = $from;
        }
        if (!empty($a['created_to']) && ($to = to_utc($a['created_to'] . ' 23:59:59'))) {
            $w[] = 'x.created_at <= ?';
            $p[] = $to;
        }
        if ($entity === 'lead') {
            if (!empty($a['status_id'])) {
                $w[] = 'x.status_id = ?';
                $p[] = (int) $a['status_id'];
            }
            if (isset($a['score_min'])) {
                $w[] = 'x.score >= ?';
                $p[] = (int) $a['score_min'];
            }
            if (isset($a['score_max'])) {
                $w[] = 'x.score <= ?';
                $p[] = (int) $a['score_max'];
            }
            if (!empty($a['meta_only'])) {
                $w[] = 'x.meta_lead_id IS NOT NULL';
            }
        }
        if ($entity === 'lead' || $entity === 'contact') {
            if (!empty($a['source_id'])) {
                $w[] = 'x.source_id = ?';
                $p[] = (int) $a['source_id'];
            }
            if (!empty($a['city'])) {
                $w[] = 'x.city = ?';
                $p[] = (string) $a['city'];
            }
        }
        if ($entity === 'customer' && !empty($a['customer_status'])) {
            $w[] = 'x.status = ?';
            $p[] = (string) $a['customer_status'];
        }
        return [implode(' AND ', $w), $p];
    }

    /** Normalized address for a channel (lower-cased email / digits-only phone) or null when missing / invalid. */
    public static function normalizeAddress(string $channel, ?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        if ($channel === 'email') {
            $email = strtolower($raw);
            return filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 190 ? $email : null;
        }
        $digits = (string) preg_replace('/\D+/', '', $raw);
        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * Everyone matched by the audience who gave marketing consent, each with the address for the channel and
     * status pending, or skipped (with the reason) when the address is missing / invalid / unsubscribed.
     * @param int[] $scope owner ids the sender may target ([] = everyone)
     * @return array<int, array{entity_id:int, name:string, address:?string, status:string, error:?string, vars:array}>
     */
    public static function resolve(string $channel, array $a, array $scope): array
    {
        $entity = $a['entity'] ?? 'lead';
        [$from, $select, $consent] = self::entitySql($entity);
        [$where, $params] = self::whereSql($a, $scope);
        $rows = DB::select("SELECT $select FROM $from WHERE $where AND $consent ORDER BY x.id", $params);
        $unsubList = DB::column('SELECT address FROM marketing_unsubscribes WHERE organization_id = ? AND channel = ?', [Tenant::id(), $channel]);
        $unsub = array_flip($unsubList);
        // Phone opt-outs (e.g. an SMS "STOP" from +91 98765 43210) also match numbers stored without the country code.
        $unsubTail = [];
        if ($channel !== 'email') {
            foreach ($unsubList as $u) {
                if (strlen((string) $u) >= 10) {
                    $unsubTail[substr((string) $u, -10)] = true;
                }
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $full = trim((string) $r['full_name']);
            $first = trim((string) $r['first_name']);
            $last = trim((string) $r['last_name']);
            if ($first === '' && $full !== '') {
                $parts = preg_split('/\s+/', $full, 2) ?: [];
                $first = $parts[0] ?? '';
                $last = $last !== '' ? $last : ($parts[1] ?? '');
            }
            $raw = $channel === 'email' ? $r['email'] : ($r['mobile'] ?: $r['phone']);
            $address = self::normalizeAddress($channel, $raw);
            $error = null;
            if ($address === null) {
                $error = trim((string) $raw) === '' ? ($channel === 'email' ? 'No email address' : 'No phone number') : 'Invalid address';
            } elseif (isset($unsub[$address]) || ($channel !== 'email' && strlen($address) >= 10 && isset($unsubTail[substr($address, -10)]))) {
                $error = 'Unsubscribed';
            }
            $out[] = [
                'entity_id' => (int) $r['id'],
                'name' => mb_substr($full !== '' ? $full : trim("$first $last"), 0, 190),
                'address' => $address ?? (trim((string) $raw) !== '' ? mb_substr(trim((string) $raw), 0, 190) : null),
                'status' => $error ? 'skipped' : 'pending',
                'error' => $error,
                'vars' => [
                    'first_name' => $first, 'last_name' => $last, 'full_name' => $full, 'company' => (string) $r['company'],
                    'city' => (string) $r['city'], 'owner_name' => (string) $r['owner_name'],
                ],
            ];
        }
        return $out;
    }

    /** Audience size before sending: who would receive it and why the others would not. */
    public static function count(string $channel, array $a, array $scope): array
    {
        $entity = $a['entity'] ?? 'lead';
        [$from, , $consent] = self::entitySql($entity);
        [$where, $params] = self::whereSql($a, $scope);
        $matched = (int) DB::value("SELECT COUNT(*) FROM $from WHERE $where", $params);
        $consented = (int) DB::value("SELECT COUNT(*) FROM $from WHERE $where AND $consent", $params);
        $res = ['matched' => $matched, 'no_consent' => $matched - $consented, 'eligible' => 0, 'skipped' => 0, 'invalid' => 0, 'unsubscribed' => 0];
        foreach (self::resolve($channel, $a, $scope) as $r) {
            if ($r['status'] === 'pending') {
                $res['eligible']++;
            } else {
                $res['skipped']++;
                $r['error'] === 'Unsubscribed' ? $res['unsubscribed']++ : $res['invalid']++;
            }
        }
        return $res;
    }

    /** Human summary of an audience definition (for lists and the show page). */
    public static function describe(array $a): string
    {
        $entity = $a['entity'] ?? 'lead';
        $parts = [self::ENTITIES[$entity] ?? 'Leads'];
        $org = Tenant::id();
        if (!empty($a['status_id'])) {
            $parts[] = 'status ' . (DB::value('SELECT name FROM lead_statuses WHERE id = ? AND organization_id = ?', [$a['status_id'], $org]) ?? '?');
        }
        if (!empty($a['source_id'])) {
            $parts[] = 'source ' . (DB::value('SELECT name FROM lead_sources WHERE id = ? AND organization_id = ?', [$a['source_id'], $org]) ?? '?');
        }
        if (!empty($a['owner_id'])) {
            $parts[] = 'owner ' . (DB::value('SELECT name FROM users WHERE id = ? AND organization_id = ?', [$a['owner_id'], $org]) ?? '?');
        }
        if (!empty($a['city'])) {
            $parts[] = 'city ' . $a['city'];
        }
        if (isset($a['score_min']) || isset($a['score_max'])) {
            $parts[] = 'score ' . ($a['score_min'] ?? '…') . '–' . ($a['score_max'] ?? '…');
        }
        if (!empty($a['created_from']) || !empty($a['created_to'])) {
            $parts[] = 'created ' . ($a['created_from'] ?? '…') . ' → ' . ($a['created_to'] ?? '…');
        }
        if (!empty($a['meta_only'])) {
            $parts[] = 'Meta leads only';
        }
        if (!empty($a['customer_status'])) {
            $parts[] = strtolower(self::CUSTOMER_STATUSES[$a['customer_status']] ?? '') . ' customers';
        }
        return implode(' · ', $parts);
    }

    // ------------------------------------------------------------------ unsubscribe links

    /** Signed, table-free token identifying org + channel + address: base64url(payload).hmac. */
    public static function unsubscribeToken(int $orgId, string $channel, string $address): string
    {
        $payload = $orgId . '|' . $channel . '|' . $address;
        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=') . '.' . substr(Crypto::hashToken('unsubscribe|' . $payload), 0, 32);
    }

    /** @return array{organization_id:int, channel:string, address:string}|null */
    public static function parseUnsubscribeToken(string $token): ?array
    {
        if (strlen($token) > 600 || !preg_match('/^([A-Za-z0-9_-]+)\.([0-9a-f]{32})$/', $token, $m)) {
            return null;
        }
        $payload = base64_decode(strtr($m[1], '-_', '+/'), true);
        if ($payload === false || !hash_equals(substr(Crypto::hashToken('unsubscribe|' . $payload), 0, 32), $m[2])) {
            return null;
        }
        $parts = explode('|', $payload, 3);
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || !isset(self::CHANNELS[$parts[1]]) || $parts[2] === '') {
            return null;
        }
        return ['organization_id' => (int) $parts[0], 'channel' => $parts[1], 'address' => $parts[2]];
    }

    public static function unsubscribe(string $channel, string $address, string $source = 'link'): void
    {
        DB::query(
            'INSERT IGNORE INTO marketing_unsubscribes (organization_id, channel, address, source, created_at) VALUES (?, ?, ?, ?, ?)',
            [Tenant::id(), $channel, $address, $source, DB::now()]
        );
    }

    public static function isUnsubscribed(string $channel, string $address): bool
    {
        return (bool) DB::value('SELECT 1 FROM marketing_unsubscribes WHERE organization_id = ? AND channel = ? AND address = ?', [Tenant::id(), $channel, $address]);
    }

    // ------------------------------------------------------------------ sending

    /**
     * Move a draft / scheduled campaign to "sending" and snapshot its recipients, atomically (row lock), so the
     * snapshot is taken exactly once even when a user and cron race. $scope (owner ids the sender may target)
     * is stored with the audience; null keeps the scope stored when the campaign was scheduled.
     */
    public static function start(int $campaignId, ?array $scope = null, ?int $userId = null, array $fromStatuses = ['draft', 'scheduled']): bool
    {
        return DB::transaction(function () use ($campaignId, $scope, $userId, $fromStatuses) {
            $row = DB::first('SELECT * FROM campaigns WHERE id = ? AND organization_id = ? AND deleted_at IS NULL FOR UPDATE', [$campaignId, Tenant::id()]);
            if (!$row || !in_array($row['status'], $fromStatuses, true)) {
                return false;
            }
            $c = Campaign::cast($row);
            $audience = $c['audience'];
            if ($scope !== null) {
                $audience['scope'] = array_values(array_map('intval', $scope));
            }
            $now = DB::now();
            $data = ['status' => 'sending', 'started_at' => $now, 'audience' => $audience, 'updated_at' => $now];
            if ($userId) {
                $data['sent_by'] = $userId;
            }
            DB::update('campaigns', $data, ['id' => $campaignId, 'organization_id' => Tenant::id()]);
            self::snapshot($campaignId, $c['channel'], $audience);
            self::refreshCounters($campaignId);
            return true;
        });
    }

    private static function snapshot(int $campaignId, string $channel, array $audience): void
    {
        $org = Tenant::id();
        $now = DB::now();
        $recipients = self::resolve($channel, $audience, (array) ($audience['scope'] ?? []));
        $entity = $audience['entity'] ?? 'lead';
        foreach (array_chunk($recipients, 200) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $r) {
                $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push($params, $org, $campaignId, $entity, $r['entity_id'], $r['name'], $r['address'],
                    json_encode($r['vars'], JSON_UNESCAPED_UNICODE), $r['status'], $r['error'], $now);
            }
            DB::query('INSERT IGNORE INTO campaign_recipients (organization_id, campaign_id, entity_type, entity_id, name, address, vars, status, error, created_at) VALUES '
                . implode(', ', $values), $params);
        }
    }

    /** Recompute total / sent / failed / skipped from the recipient rows. */
    public static function refreshCounters(int $campaignId): array
    {
        $n = ['pending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        foreach (DB::select('SELECT status, COUNT(*) AS n FROM campaign_recipients WHERE organization_id = ? AND campaign_id = ? GROUP BY status', [Tenant::id(), $campaignId]) as $r) {
            $n[$r['status']] = (int) $r['n'];
        }
        DB::update('campaigns', [
            'total_recipients' => array_sum($n), 'sent_count' => $n['sent'], 'failed_count' => $n['failed'], 'skipped_count' => $n['skipped'], 'updated_at' => DB::now(),
        ], ['id' => $campaignId, 'organization_id' => Tenant::id()]);
        return $n;
    }

    /**
     * Send the next batch of a "sending" campaign. Rows are claimed with a single UPDATE ... LIMIT carrying a random
     * token before anything is sent, so concurrent runs never pick the same recipient twice.
     * @return array{sent:int, failed:int, done:bool}
     */
    public static function processBatch(int $campaignId, int $limit = self::BATCH): array
    {
        $org = Tenant::id();
        $out = ['sent' => 0, 'failed' => 0, 'done' => false];
        $c = Campaign::find($campaignId);
        if (!$c || $c['status'] !== 'sending') {
            return $out;
        }
        $now = DB::now();
        // A run that died mid-batch leaves claimed rows behind: mark them failed instead of risking a duplicate send.
        DB::query(
            "UPDATE campaign_recipients SET status = 'failed', error = 'Interrupted while sending (not retried to avoid duplicates)'
             WHERE organization_id = ? AND campaign_id = ? AND status = 'pending' AND claim_token IS NOT NULL AND claimed_at < ?",
            [$org, $campaignId, gmdate('Y-m-d H:i:s', time() - self::STALE_CLAIM_SECONDS)]
        );
        $token = bin2hex(random_bytes(16));
        DB::query(
            "UPDATE campaign_recipients SET claim_token = ?, claimed_at = ? WHERE organization_id = ? AND campaign_id = ? AND status = 'pending' AND claim_token IS NULL ORDER BY id LIMIT " . max(1, $limit),
            [$token, $now, $org, $campaignId]
        );
        $rows = DB::select("SELECT * FROM campaign_recipients WHERE organization_id = ? AND campaign_id = ? AND claim_token = ? AND status = 'pending' ORDER BY id", [$org, $campaignId, $token]);
        $orgName = (string) (Tenant::org()['name'] ?? '');
        $userId = $c['sent_by'] ? (int) $c['sent_by'] : ($c['created_by'] ? (int) $c['created_by'] : null);
        foreach ($rows as $i => $r) {
            if ($i > 0 && $i % 25 === 0 && DB::value('SELECT status FROM campaigns WHERE id = ?', [$campaignId]) !== 'sending') {
                break; // cancelled meanwhile: cancel() marks the remaining rows skipped
            }
            $vars = (json_decode((string) $r['vars'], true) ?: []) + ['org_name' => $orgName];
            $vars['org_name'] = $orgName;
            try {
                $res = self::deliver($c, (string) $r['address'], $vars, $userId);
            } catch (\Throwable $e) {
                \App\Core\Logger::exception($e, 'campaigns');
                $res = ['ok' => false, 'error' => $e->getMessage()];
            }
            DB::update('campaign_recipients', [
                'status' => $res['ok'] ? 'sent' : 'failed',
                'error' => $res['ok'] ? null : mb_substr((string) ($res['error'] ?? 'Failed'), 0, 500),
                'sent_at' => $res['ok'] ? DB::now() : null,
            ], ['id' => $r['id'], 'organization_id' => $org]);
            $res['ok'] ? $out['sent']++ : $out['failed']++;
        }
        // Rows of this batch left unsent because the campaign was cancelled midway.
        DB::query(
            "UPDATE campaign_recipients SET status = 'skipped', error = 'Campaign cancelled' WHERE organization_id = ? AND campaign_id = ? AND claim_token = ? AND status = 'pending'",
            [$org, $campaignId, $token]
        );
        $n = self::refreshCounters($campaignId);
        if ($n['pending'] === 0) {
            $final = $n['sent'] === 0 && $n['failed'] > 0 ? 'failed' : 'sent';
            DB::query("UPDATE campaigns SET status = ?, finished_at = ?, updated_at = ? WHERE id = ? AND organization_id = ? AND status = 'sending'", [$final, DB::now(), DB::now(), $campaignId, $org]);
            $out['done'] = true;
        }
        return $out;
    }

    /** @return array{ok:bool, error:?string} */
    private static function deliver(array $c, string $address, array $vars, ?int $userId): array
    {
        $ctx = ['related_type' => 'campaign', 'related_id' => (int) $c['id'], 'user_id' => $userId];
        return match ($c['channel']) {
            'email' => Mailer::send(
                $address,
                mb_substr(self::render((string) $c['subject'], $vars), 0, 255),
                self::emailHtml((string) $c['body'], $vars, url('/u/' . self::unsubscribeToken(Tenant::id(), 'email', $address))),
                $ctx + ['organization_id' => Tenant::id()]
            ),
            'whatsapp' => Channels::whatsapp(
                $address,
                self::hasWaTemplate($c) ? self::waTemplateMessage(self::waTemplateOf($c), $vars) : ['text' => self::render((string) $c['body'], $vars)],
                $ctx
            ),
            'sms' => Channels::sms($address, self::smsText((string) $c['body'], $vars, (int) ($c['sms_optout_suffix'] ?? 1) === 1), $ctx),
            default => ['ok' => false, 'error' => 'Unknown channel'],
        };
    }

    /** Cancel a scheduled / sending campaign; recipients not yet claimed by a running batch become skipped. */
    public static function cancel(int $campaignId): bool
    {
        $org = Tenant::id();
        $ok = DB::query(
            "UPDATE campaigns SET status = 'cancelled', finished_at = ?, updated_at = ? WHERE id = ? AND organization_id = ? AND status IN ('draft', 'scheduled', 'sending') AND deleted_at IS NULL",
            [DB::now(), DB::now(), $campaignId, $org]
        )->rowCount() > 0;
        if ($ok) {
            DB::query(
                "UPDATE campaign_recipients SET status = 'skipped', error = 'Campaign cancelled' WHERE organization_id = ? AND campaign_id = ? AND status = 'pending' AND claim_token IS NULL",
                [$org, $campaignId]
            );
            self::refreshCounters($campaignId);
        }
        return $ok;
    }
}
