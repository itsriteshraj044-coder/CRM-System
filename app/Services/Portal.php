<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\Session;
use App\Core\Settings;

/**
 * Customer Portal: settings, client identity resolution and the records a signed-in client may see.
 *
 * The portal identity lives in the session under its own key (SESSION_KEY) and is completely separate from staff
 * authentication (auth_user_id): a portal session never grants CRM access and a staff session never opens the portal.
 * Every query here is explicitly scoped to the organization AND to the customer / contact ids that match the
 * client's verified email address in that organization.
 */
final class Portal
{
    public const SESSION_KEY = 'portal_identity';
    /** Magic links expire after 30 minutes. */
    public const TOKEN_TTL = 1800;
    /** Absolute lifetime of a portal session (independent of activity). */
    public const SESSION_TTL = 43200;
    public const SECTIONS = ['invoices' => 'Invoices', 'quotes' => 'Quotations', 'tickets' => 'Support tickets', 'documents' => 'Documents to sign'];
    /** Feature module each section depends on (documents: the table must also exist). */
    public const SECTION_MODULES = ['invoices' => 'sales_docs', 'quotes' => 'sales_docs', 'tickets' => 'helpdesk', 'documents' => 'documents'];
    /** Sign-in requests allowed per IP / per email address within 15 minutes. */
    public const IP_MAX = 20;
    public const EMAIL_MAX = 5;
    public const WINDOW = 900;

    private static array $tables = [];
    private static array $columns = [];

    // ------------------------------------------------------------------ settings

    /** Portal settings of an organization, with defaults. */
    public static function settings(int $orgId): array
    {
        $sections = Settings::org('portal.sections', null, $orgId);
        if (!is_array($sections)) {
            $sections = array_keys(self::SECTIONS);
        }
        return [
            'enabled' => (string) Settings::org('portal.enabled', '0', $orgId) === '1',
            'headline' => (string) Settings::org('portal.headline', 'Welcome to your client portal', $orgId),
            'welcome' => (string) Settings::org('portal.welcome', 'View your invoices, quotations and support requests in one place.', $orgId),
            'sections' => array_values(array_intersect(array_keys(self::SECTIONS), $sections)),
            'allow_new_tickets' => (string) Settings::org('portal.allow_new_tickets', '1', $orgId) === '1',
        ];
    }

    /** Sections that are switched on AND whose module (and table, for documents) is available. */
    public static function activeSections(int $orgId, array $settings): array
    {
        $out = [];
        foreach ($settings['sections'] as $s) {
            $module = self::SECTION_MODULES[$s] ?? null;
            if ($s === 'documents') {
                if (self::documentsSource() !== null && (!isset(\App\Core\Config::get('modules.features')['documents']) || Modules::enabled('documents', $orgId))) {
                    $out[] = $s;
                }
                continue;
            }
            if ($module && Modules::enabled($module, $orgId)) {
                $out[] = $s;
            }
        }
        return $out;
    }

    /**
     * The organization behind a portal slug, only when the portal can be used: organization exists and is not
     * suspended / cancelled, the "portal" module is enabled and the org admin switched the portal on. Otherwise 404.
     */
    public static function resolveOrg(string $slug): array
    {
        $org = preg_match('/^[a-z0-9-]{1,120}$/', $slug)
            ? DB::first('SELECT * FROM organizations WHERE slug = ? AND deleted_at IS NULL', [$slug])
            : null;
        if (!$org || in_array($org['status'], ['suspended', 'cancelled'], true)
            || !Modules::enabled('portal', (int) $org['id']) || !self::settings((int) $org['id'])['enabled']) {
            throw new HttpException(404, 'Page not found.');
        }
        return $org;
    }

    public static function url(string $slug, string $path = ''): string
    {
        return '/portal/' . $slug . $path;
    }

    // ------------------------------------------------------------------ identity

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Customers and contacts of the organization whose email matches (case-insensitive). A customer's linked contact
     * and the customers a matched contact is the contact person of are included too.
     *
     * @return array{customer_ids: int[], contact_ids: int[], name: string, company_id: ?int}
     */
    public static function match(int $orgId, string $email): array
    {
        $email = self::normalizeEmail($email);
        $out = ['customer_ids' => [], 'contact_ids' => [], 'name' => '', 'company_id' => null];
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $out;
        }
        $customers = DB::select('SELECT id, name, contact_id, company_id FROM customers WHERE organization_id = ? AND LOWER(email) = ? AND deleted_at IS NULL ORDER BY id LIMIT 50', [$orgId, $email]);
        $contacts = DB::select("SELECT id, CONCAT_WS(' ', first_name, last_name) AS name, company_id FROM contacts WHERE organization_id = ? AND LOWER(email) = ? AND deleted_at IS NULL ORDER BY id LIMIT 50", [$orgId, $email]);
        $contactIds = array_map(fn ($r) => (int) $r['id'], $contacts);
        foreach ($customers as $c) {
            if ($c['contact_id']) {
                $contactIds[] = (int) $c['contact_id'];
            }
        }
        $contactIds = array_values(array_unique($contactIds));
        $customerIds = array_map(fn ($r) => (int) $r['id'], $customers);
        if ($contactIds) {
            $in = implode(',', array_fill(0, count($contactIds), '?'));
            foreach (DB::column("SELECT id FROM customers WHERE organization_id = ? AND contact_id IN ($in) AND deleted_at IS NULL LIMIT 50", [$orgId, ...$contactIds]) as $id) {
                $customerIds[] = (int) $id;
            }
            // Linked contacts must still exist in this organization
            $contactIds = array_map('intval', DB::column("SELECT id FROM contacts WHERE organization_id = ? AND id IN ($in) AND deleted_at IS NULL", [$orgId, ...$contactIds]));
        }
        $out['customer_ids'] = array_values(array_unique($customerIds));
        $out['contact_ids'] = $contactIds;
        $first = $contacts[0] ?? $customers[0] ?? null;
        $out['name'] = $first ? trim((string) $first['name']) : '';
        $out['company_id'] = ($customers[0]['company_id'] ?? null) ? (int) $customers[0]['company_id'] : (($contacts[0]['company_id'] ?? null) ? (int) $contacts[0]['company_id'] : null);
        return $out;
    }

    public static function hasMatch(array $m): bool
    {
        return $m['customer_ids'] !== [] || $m['contact_ids'] !== [];
    }

    public static function login(int $orgId, string $email, array $match): void
    {
        Session::regenerate();
        Session::put(self::SESSION_KEY, [
            'org_id' => $orgId, 'email' => self::normalizeEmail($email), 'name' => $match['name'],
            'customer_ids' => $match['customer_ids'], 'contact_ids' => $match['contact_ids'], 'started_at' => time(),
        ]);
    }

    public static function logout(): void
    {
        Session::forget(self::SESSION_KEY);
        Session::regenerate();
    }

    /**
     * The signed-in client of this organization, or null. Expired sessions, sessions of another organization and
     * identities whose email no longer matches any customer / contact are rejected. The id lists are refreshed on
     * every request so a deleted customer loses access immediately.
     */
    public static function identity(int $orgId): ?array
    {
        $id = Session::get(self::SESSION_KEY);
        if (!is_array($id) || (int) ($id['org_id'] ?? 0) !== $orgId || empty($id['email'])) {
            return null;
        }
        if (time() - (int) ($id['started_at'] ?? 0) > self::SESSION_TTL) {
            Session::forget(self::SESSION_KEY);
            return null;
        }
        $m = self::match($orgId, (string) $id['email']);
        if (!self::hasMatch($m)) {
            Session::forget(self::SESSION_KEY);
            return null;
        }
        $id = array_merge($id, ['customer_ids' => $m['customer_ids'], 'contact_ids' => $m['contact_ids'], 'company_id' => $m['company_id'], 'name' => $m['name'] ?: ($id['name'] ?? '')]);
        Session::put(self::SESSION_KEY, array_diff_key($id, ['company_id' => 1]));
        return $id;
    }

    /**
     * Audit entry for a client action. Written directly (actor "system", named after the client) instead of through
     * Audit::log, so a staff session that happens to exist in the same browser is never recorded as the actor.
     */
    public static function audit(int $orgId, string $action, ?string $entityType, ?int $entityId, string $description, string $email): void
    {
        $req = $GLOBALS['request'] ?? null;
        try {
            DB::insert('audit_logs', [
                'organization_id' => $orgId, 'actor_type' => 'system', 'actor_id' => null,
                'actor_name' => mb_substr('Client portal: ' . $email, 0, 190), 'action' => $action,
                'entity_type' => $entityType, 'entity_id' => $entityId, 'description' => mb_substr($description, 0, 500),
                'changes' => null, 'ip' => $req?->ip(), 'user_agent' => $req?->userAgent(), 'created_at' => DB::now(),
            ]);
        } catch (\Throwable $e) {
            \App\Core\Logger::exception($e);
        }
    }

    // ------------------------------------------------------------------ magic links

    public static function ipKey(string $ip): string
    {
        return 'portal-ip:' . $ip;
    }

    public static function emailKey(int $orgId, string $email): string
    {
        return 'portal-email:' . $orgId . ':' . hash('sha256', self::normalizeEmail($email));
    }

    /** Store a new single-use link (hash only) and return the plain token. */
    public static function issueToken(int $orgId, string $email, string $ip): string
    {
        do {
            $token = bin2hex(random_bytes(32));
        } while (ctype_digit($token)); // the router turns all-digit parameters into integers
        // Housekeeping: drop this address's old links (at most one live link per client) and long-expired ones.
        DB::delete('portal_login_tokens', ['organization_id' => $orgId, 'email' => self::normalizeEmail($email)]);
        DB::query('DELETE FROM portal_login_tokens WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
        DB::insert('portal_login_tokens', [
            'organization_id' => $orgId, 'email' => self::normalizeEmail($email), 'token_hash' => hash('sha256', $token),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::TOKEN_TTL), 'ip' => mb_substr($ip, 0, 45), 'created_at' => DB::now(),
        ]);
        return $token;
    }

    /** Validate and consume a link of this organization. Returns the email or null (unknown, other org, expired, used). */
    public static function consumeToken(int $orgId, string $token): ?string
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $row = DB::first('SELECT * FROM portal_login_tokens WHERE token_hash = ? AND organization_id = ?', [$hash, $orgId]);
        if (!$row || !hash_equals((string) $row['token_hash'], $hash) || $row['used_at'] !== null || strtotime($row['expires_at'] . ' UTC') < time()) {
            return null;
        }
        // Atomic single use: only one request can flip used_at.
        $n = DB::query('UPDATE portal_login_tokens SET used_at = ? WHERE id = ? AND used_at IS NULL', [DB::now(), $row['id']])->rowCount();
        return $n === 1 ? (string) $row['email'] : null;
    }

    // ------------------------------------------------------------------ records

    /** "(t.customer_id IN (..) OR t.contact_id IN (..))" for the identity, with params. */
    private static function ownerClause(array $id, string $alias, bool $requesterEmail = false): array
    {
        $parts = [];
        $params = [];
        foreach (['customer_ids' => 'customer_id', 'contact_ids' => 'contact_id'] as $key => $col) {
            $ids = array_values(array_map('intval', $id[$key] ?? []));
            if ($ids) {
                $parts[] = "$alias.$col IN (" . implode(',', array_fill(0, count($ids), '?')) . ')';
                array_push($params, ...$ids);
            }
        }
        if ($requesterEmail) {
            $parts[] = "LOWER($alias.requester_email) = ?";
            $params[] = self::normalizeEmail((string) $id['email']);
        }
        return [$parts ? '(' . implode(' OR ', $parts) . ')' : '0 = 1', $params];
    }

    /** Invoices / quotes of the client: never drafts, void or deleted documents. */
    public static function salesDocs(int $orgId, array $id, string $type): array
    {
        [$w, $p] = self::ownerClause($id, 'd');
        $statuses = $type === 'invoice' ? ['sent', 'partially_paid', 'paid'] : ['sent', 'accepted', 'declined', 'converted'];
        return DB::select(
            "SELECT d.* FROM sales_documents d WHERE d.organization_id = ? AND d.type = ? AND d.deleted_at IS NULL
               AND d.status IN ('" . implode("','", $statuses) . "') AND $w
             ORDER BY d.issue_date DESC, d.id DESC LIMIT 100",
            [$orgId, $type, ...$p]
        );
    }

    public static function tickets(int $orgId, array $id): array
    {
        [$w, $p] = self::ownerClause($id, 't', true);
        return DB::select(
            "SELECT t.id, t.number, t.subject, t.status, t.priority, t.created_at, t.updated_at FROM tickets t
             WHERE t.organization_id = ? AND t.deleted_at IS NULL AND $w ORDER BY FIELD(t.status, 'open', 'pending', 'on_hold', 'resolved', 'closed'), t.updated_at DESC, t.id DESC LIMIT 100",
            [$orgId, ...$p]
        );
    }

    /** One ticket of the client (null when it is not theirs). */
    public static function ticket(int $orgId, array $id, int $ticketId): ?array
    {
        [$w, $p] = self::ownerClause($id, 't', true);
        return DB::first("SELECT t.* FROM tickets t WHERE t.id = ? AND t.organization_id = ? AND t.deleted_at IS NULL AND $w", [$ticketId, $orgId, ...$p]);
    }

    /** Public conversation of a ticket: internal notes are never selected. */
    public static function ticketThread(int $orgId, int $ticketId): array
    {
        return DB::select(
            'SELECT r.id, r.body, r.user_id, r.created_at, u.name AS user_name FROM ticket_replies r LEFT JOIN users u ON u.id = r.user_id
             WHERE r.organization_id = ? AND r.ticket_id = ? AND r.is_internal = 0 ORDER BY r.id',
            [$orgId, $ticketId]
        );
    }

    // ------------------------------------------------------------------ optional tables (other modules)

    public static function tableExists(string $table): bool
    {
        if (!array_key_exists($table, self::$tables)) {
            try {
                self::$tables[$table] = (bool) DB::value('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
            } catch (\Throwable) {
                self::$tables[$table] = false;
            }
        }
        return self::$tables[$table];
    }

    public static function columns(string $table): array
    {
        if (!isset(self::$columns[$table])) {
            self::$columns[$table] = self::tableExists($table)
                ? array_map('strval', DB::column('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]))
                : [];
        }
        return self::$columns[$table];
    }

    /** Test helper / long-running processes: forget the cached schema checks. */
    public static function flushSchemaCache(): void
    {
        self::$tables = [];
        self::$columns = [];
    }

    private static function pick(array $cols, array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if (in_array($c, $cols, true)) {
                return $c;
            }
        }
        return null;
    }

    /**
     * How documents to sign can be read, when the Documents & E-Sign module's table exists: the columns holding the
     * title, status, signing token and the links to customers / contacts (or signer email). Null = not available.
     */
    public static function documentsSource(): ?array
    {
        $cols = self::columns('documents');
        if (!$cols || !in_array('organization_id', $cols, true)) {
            return null;
        }
        $src = [
            'title' => self::pick($cols, ['title', 'name', 'subject']),
            'status' => self::pick($cols, ['status']),
            'token' => self::pick($cols, ['sign_token', 'signing_token', 'public_token', 'token']),
            'customer' => self::pick($cols, ['customer_id']),
            'contact' => self::pick($cols, ['contact_id']),
            'email' => self::pick($cols, ['signer_email', 'recipient_email', 'email']),
            'deleted' => self::pick($cols, ['deleted_at']),
            'date' => self::pick($cols, ['sent_at', 'created_at']),
            'signers' => null,
        ];
        // Per-signer tokens (document_signers / document_recipients) take precedence when present.
        foreach (['document_signers', 'document_recipients'] as $t) {
            $sc = self::columns($t);
            $tok = self::pick($sc, ['sign_token', 'signing_token', 'public_token', 'token']);
            $em = self::pick($sc, ['email', 'signer_email']);
            if ($sc && $tok && $em && in_array('document_id', $sc, true)) {
                $src['signers'] = ['table' => $t, 'token' => $tok, 'email' => $em, 'status' => self::pick($sc, ['status']), 'org' => in_array('organization_id', $sc, true)];
                break;
            }
        }
        if (!$src['title'] || (!$src['signers'] && (!$src['token'] || (!$src['customer'] && !$src['contact'] && !$src['email'])))) {
            return null;
        }
        return $src;
    }

    /** Documents of the client with their signing link (drafts, void / cancelled and deleted documents excluded). */
    public static function documents(int $orgId, array $id): array
    {
        $src = self::documentsSource();
        if (!$src) {
            return [];
        }
        $q = DB::ident('d.' . $src['title']) . ' AS title';
        $q .= $src['status'] ? ', ' . DB::ident('d.' . $src['status']) . ' AS status' : ", '' AS status";
        $q .= $src['date'] ? ', ' . DB::ident('d.' . $src['date']) . ' AS doc_date' : ', NULL AS doc_date';
        $where = ['d.organization_id = ?'];
        $params = [$orgId];
        if ($src['deleted']) {
            $where[] = 'd.' . DB::ident($src['deleted']) . ' IS NULL';
        }
        if ($src['status']) {
            $where[] = 'd.' . DB::ident($src['status']) . " NOT IN ('draft', 'void', 'voided', 'cancelled', 'canceled')";
        }
        try {
            if ($src['signers']) {
                $s = $src['signers'];
                $join = 'JOIN ' . DB::ident($s['table']) . ' s ON s.document_id = d.id' . ($s['org'] ? ' AND s.organization_id = d.organization_id' : '');
                $q .= ', ' . DB::ident('s.' . $s['token']) . ' AS token';
                if ($s['status']) {
                    $q .= ', ' . DB::ident('s.' . $s['status']) . ' AS signer_status';
                }
                $where[] = 'LOWER(' . DB::ident('s.' . $s['email']) . ') = ?';
                $params[] = self::normalizeEmail((string) $id['email']);
                $sql = "SELECT d.id, $q FROM documents d $join WHERE " . implode(' AND ', $where) . ' ORDER BY d.id DESC LIMIT 100';
            } else {
                $q .= ', ' . DB::ident('d.' . $src['token']) . ' AS token';
                $or = [];
                foreach (['customer' => 'customer_ids', 'contact' => 'contact_ids'] as $k => $key) {
                    $ids = array_values(array_map('intval', $id[$key] ?? []));
                    if ($src[$k] && $ids) {
                        $or[] = DB::ident('d.' . $src[$k]) . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                        array_push($params, ...$ids);
                    }
                }
                if ($src['email']) {
                    $or[] = 'LOWER(' . DB::ident('d.' . $src['email']) . ') = ?';
                    $params[] = self::normalizeEmail((string) $id['email']);
                }
                if (!$or) {
                    return [];
                }
                $where[] = '(' . implode(' OR ', $or) . ')';
                $sql = "SELECT d.id, $q FROM documents d WHERE " . implode(' AND ', $where) . ' ORDER BY d.id DESC LIMIT 100';
            }
            $rows = DB::select($sql, $params);
        } catch (\Throwable $e) {
            \App\Core\Logger::exception($e);
            return [];
        }
        return array_values(array_filter($rows, fn ($r) => is_string($r['token']) && $r['token'] !== ''));
    }
}
